<?php

namespace App\Services\Courses;

use App\Enums\CourseEnrollmentStatus;
use App\Enums\CourseStatus;
use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Services\ToolboxEvents\ToolboxOutboxService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The two course reminders, to the LEARNER only (decided: no manager alerts):
 *
 *  due soon: an open enrollment due within `reminder_days_before` days
 *            (today included) that has not had this reminder;
 *  overdue:  an open enrollment past its due date that has not had this one.
 *
 * Each kind goes out ONCE per enrollment - `reminded_soon_at` /
 * `reminded_overdue_at` are set in the same transaction that writes the
 * notification to the outbox, after the rows are locked. Two overlapping runs
 * can never both send one. Moving the due date (Phase 4) clears both, so the
 * new date gets its own reminders.
 *
 * Only published courses: a draft has no learners, and an archived course is
 * withdrawn (learners cannot open it).
 *
 * A row that is already overdue never gets "due soon" - it gets "overdue".
 * Recipients of the same course and due date share one envelope (500 max).
 */
class CourseReminderService
{
    public const DUE_SOON = 'due_soon';

    public const OVERDUE = 'overdue';

    private const BATCH = 500;

    public function __construct(private readonly ToolboxOutboxService $outbox) {}

    /**
     * @return array{due_soon: int, overdue: int}
     */
    public function run(bool $dryRun = false): array
    {
        $today = CarbonImmutable::now('UTC')->startOfDay();

        if ($dryRun) {
            return [
                self::DUE_SOON => $this->candidates(self::DUE_SOON, $today)->count(),
                self::OVERDUE => $this->candidates(self::OVERDUE, $today)->count(),
            ];
        }

        return [
            self::DUE_SOON => $this->send(self::DUE_SOON, $today),
            self::OVERDUE => $this->send(self::OVERDUE, $today),
        ];
    }

    /**
     * @return Builder<CourseEnrollment>
     */
    public function candidates(string $kind, CarbonImmutable $today): Builder
    {
        // Self-started enrollments have no due date: nothing to remind about.
        $query = CourseEnrollment::query()
            ->open()
            ->whereNotNull('due_date')
            ->whereHas('course', fn (Builder $q) => $q->where('status', CourseStatus::Published->value));

        if ($kind === self::DUE_SOON) {
            $until = $today->addDays((int) config('toolbox.courses.reminder_days_before'));

            // `< the day after` rather than `<= the last day`: SQLite keeps a
            // date as "Y-m-d 00:00:00", which sorts AFTER "Y-m-d" as text.
            return $query
                ->whereNull('reminded_soon_at')
                ->where('due_date', '>=', $today->toDateString())
                ->where('due_date', '<', $until->addDay()->toDateString());
        }

        return $query
            ->whereNull('reminded_overdue_at')
            ->where('due_date', '<', $today->toDateString());
    }

    private function send(string $kind, CarbonImmutable $today): int
    {
        $column = $kind === self::DUE_SOON ? 'reminded_soon_at' : 'reminded_overdue_at';
        $sent = 0;

        $this->candidates($kind, $today)
            ->select('id')
            ->chunkById(self::BATCH, function (Collection $chunk) use ($kind, $column, $today, &$sent) {
                $sent += DB::transaction(function () use ($chunk, $kind, $column, $today) {
                    // Claim under lock: only rows still un-reminded (and still
                    // open) are sent, so an overlapping run finds nothing.
                    $rows = CourseEnrollment::query()
                        ->whereIn('id', $chunk->pluck('id'))
                        ->whereNull($column)
                        ->whereIn('status', [CourseEnrollmentStatus::NotStarted->value, CourseEnrollmentStatus::InProgress->value])
                        ->lockForUpdate()
                        ->get(['id', 'course_id', 'user_id', 'due_date']);

                    if ($rows->isEmpty()) {
                        return 0;
                    }

                    CourseEnrollment::query()->whereIn('id', $rows->pluck('id'))->update([$column => now(), 'updated_at' => now()]);

                    $courses = Course::query()->whereIn('id', $rows->pluck('course_id')->unique())->get(['id', 'title'])->keyBy('id');

                    $rows->groupBy(fn (CourseEnrollment $e) => $e->course_id.'|'.$e->due_date->toDateString())
                        ->each(function (Collection $group) use ($kind, $courses, $today) {
                            $first = $group->first();
                            $this->outbox->notify(
                                $group->pluck('user_id')->map(fn ($id) => (int) $id)->unique()->values()->all(),
                                $this->message($kind, $courses[$first->course_id], $first->due_date, $today),
                            );
                        });

                    return $rows->count();
                });
            });

        return $sent;
    }

    /**
     * @return array{type: string, title: string, body: string, action_url: string}
     */
    public function message(string $kind, Course $course, CarbonImmutable $due, CarbonImmutable $today): array
    {
        $title = Str::limit($course->title, 80);
        $url = rtrim((string) config('toolbox.courses.action_url'), '/').'/'.$course->id;

        if ($kind === self::OVERDUE) {
            return [
                'type' => 'course_overdue',
                'title' => 'Overdue: '.$title,
                'body' => sprintf('It was due %s. Please finish it as soon as you can.', $due->format('M j, Y')),
                'action_url' => $url,
            ];
        }

        $days = (int) round($today->diffInDays($due->startOfDay()));

        return [
            'type' => 'course_due_soon',
            'title' => 'Due soon: '.$title,
            'body' => match ($days) {
                0 => 'It is due today.',
                1 => 'It is due tomorrow.',
                default => sprintf('It is due %s.', $due->format('M j, Y')),
            },
            'action_url' => $url,
        ];
    }
}
