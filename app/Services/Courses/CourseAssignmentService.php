<?php

namespace App\Services\Courses;

use App\Enums\CourseAudience;
use App\Enums\CourseEnrollmentSource;
use App\Enums\CourseEnrollmentStatus;
use App\Exceptions\CourseException;
use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\CourseEnrollment;
use App\Models\CourseLesson;
use App\Models\LessonProgress;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Assigning a course to people, and HQ's hand on one person's enrollment.
 *
 * Re-assigning never duplicates (UNIQUE course_id + user_id) and never resets
 * anyone:
 *   - no enrollment yet      → created (new)
 *   - cancelled              → reactivated WITH its progress (reactivate)
 *   - self-started (library) → becomes assigned: gets this assignment and due
 *                              date, keeps its progress (counted as new, and
 *                              announced - it is newly assigned to them)
 *   - assigned, open or completed → left exactly as it is (already)
 *
 * Writes lock the course row, so two admins assigning the same course at once
 * cannot race into the unique key.
 */
class CourseAssignmentService
{
    /** Rows per INSERT. */
    private const BATCH = 500;

    public function __construct(
        private readonly CourseAudienceResolver $audience,
        private readonly EnrollmentProgressService $progress,
        private readonly CourseAnnouncementService $announcements,
    ) {}

    /**
     * With $dryRun nothing is written: the counts are the preview the admin
     * sees before confirming. With $announce false nobody is announced the course.
     *
     * @param  array{audience: string, user_ids?: array<int, int>, stores?: array<int, string>, roles?: array<int, string>, due_date: string}  $data
     * @return array{assignment_id: ?int, reaches: int, new: int, already: int, reactivate: int}
     */
    public function assign(Course $course, User $by, array $data, bool $dryRun = false, bool $announce = true): array
    {
        $this->assertPublished($course);

        $audience = CourseAudience::from($data['audience']);
        $people = $this->audience->resolve(
            $audience,
            array_map('intval', $data['user_ids'] ?? []),
            $data['stores'] ?? [],
            $data['roles'] ?? [],
        );

        if ($dryRun) {
            return ['assignment_id' => null] + $this->plan($course, $people)['counts'];
        }

        if ($people === []) {
            throw ValidationException::withMessages(['audience' => 'Nobody matches this choice.']);
        }

        return DB::transaction(function () use ($course, $by, $data, $audience, $people, $announce) {
            $course = Course::query()->lockForUpdate()->findOrFail($course->id);
            $this->assertPublished($course);

            $plan = $this->plan($course, $people);
            $dueDate = $data['due_date'];

            $assignment = CourseAssignment::query()->create([
                'course_id' => $course->id,
                'audience' => $audience,
                'due_date' => $dueDate,
                'created_count' => $plan['counts']['new'],
                'skipped_count' => $plan['counts']['already'],
                'reactivated_count' => $plan['counts']['reactivate'],
                'assigned_by' => $by->id,
            ]);

            // What was picked, as picked - one row per user / store / role.
            $assignment->recordTargets(
                $audience === CourseAudience::People ? array_values(array_map('intval', $data['user_ids'] ?? [])) : [],
                $audience === CourseAudience::People ? [] : array_values($data['stores'] ?? []),
                $audience === CourseAudience::StoreRoles ? array_values($data['roles'] ?? []) : [],
            );

            $this->insertNew($course, $assignment, $plan['new'], $people, $dueDate);
            $this->reactivate($assignment, $plan['reactivate'], $people, $dueDate);
            $this->takeOverSelfStarted($assignment, $plan['from_self'], $people, $dueDate);

            // Written inside the transaction, so a rolled-back assignment never
            // announces anything. An admin who assigned the course to themselves
            // is a learner then, and is announced to like anyone else.
            if ($announce) {
                $this->announcements->upsert($course, [...$plan['new'], ...$plan['reactivate'], ...$plan['from_self']]);
            }

            return ['assignment_id' => $assignment->id] + $plan['counts'];
        });
    }

    /**
     * HQ's partial edit of one enrollment.
     *
     *  due_date:                moves it, and re-arms both reminders
     *  extra_attempt_lesson_id: one more attempt at that quiz
     *
     * @param  array{due_date?: string, extra_attempt_lesson_id?: int}  $data
     */
    public function updateEnrollment(CourseEnrollment $enrollment, array $data): CourseEnrollment
    {
        return DB::transaction(function () use ($enrollment, $data) {
            $enrollment = CourseEnrollment::query()->lockForUpdate()->findOrFail($enrollment->id);

            if ($enrollment->status === CourseEnrollmentStatus::Cancelled) {
                throw CourseException::enrollmentNotActive();
            }

            if (isset($data['due_date'])) {
                // A due date comes with an assignment: assign the course to them.
                if ($enrollment->isSelfStarted()) {
                    throw ValidationException::withMessages([
                        'due_date' => 'This person started the course themselves. Assign it to them to give a due date.',
                    ]);
                }
                $enrollment->due_date = $data['due_date'];
                $enrollment->reminded_soon_at = null;
                $enrollment->reminded_overdue_at = null;
            }

            if (isset($data['extra_attempt_lesson_id'])) {
                $this->grantExtraAttempt($enrollment, (int) $data['extra_attempt_lesson_id']);
            }

            $enrollment->save();

            return $enrollment;
        });
    }

    /**
     * Not started: deleted outright (nothing to keep). Started or completed:
     * cancelled - out of every report and "my courses", kept in history, and
     * brought back with its progress if the course is assigned to them again.
     *
     * @return string deleted | cancelled
     */
    public function unassign(CourseEnrollment $enrollment): string
    {
        return DB::transaction(function () use ($enrollment) {
            $enrollment = CourseEnrollment::query()->lockForUpdate()->findOrFail($enrollment->id);

            if ($enrollment->status === CourseEnrollmentStatus::Cancelled) {
                throw CourseException::enrollmentNotActive();
            }

            $deleted = $enrollment->status === CourseEnrollmentStatus::NotStarted
                && ! LessonProgress::query()->where('enrollment_id', $enrollment->id)->exists();

            if ($deleted) {
                $enrollment->delete();
            } else {
                $enrollment->status = CourseEnrollmentStatus::Cancelled;
                $enrollment->cancelled_at = now();
                $enrollment->save();
            }

            $this->announcements->removeRecipients(Course::query()->findOrFail($enrollment->course_id), [(int) $enrollment->user_id]);

            return $deleted ? 'deleted' : 'cancelled';
        });
    }

    /**
     * A user was deleted in pizzasys: their unfinished courses leave every
     * report (cancelled, kept in history). Completed ones are untouched.
     *
     * @return int how many enrollments were cancelled
     */
    public function cancelOpenEnrollmentsFor(int $userId): int
    {
        return CourseEnrollment::query()
            ->where('user_id', $userId)
            ->open()
            ->update([
                'status' => CourseEnrollmentStatus::Cancelled->value,
                'cancelled_at' => now(),
                'updated_at' => now(),
            ]);
    }

    // ── Internals ──────────────────────────────────────────────────────────

    private function assertPublished(Course $course): void
    {
        if (! $course->status->isLive()) {
            throw CourseException::notPublished($course->status);
        }
    }

    /**
     * Who is new, who comes back, who already has it.
     *
     * @param  array<int, ?string>  $people
     * `new` counts the self-started too: for this assignment they are new.
     *
     * @return array{new: array<int, int>, reactivate: array<int, int>, from_self: array<int, int>, counts: array{reaches: int, new: int, already: int, reactivate: int}}
     */
    private function plan(Course $course, array $people): array
    {
        $existing = [];
        foreach (array_chunk(array_keys($people), 1000) as $chunk) {
            CourseEnrollment::query()
                ->where('course_id', $course->id)
                ->whereIn('user_id', $chunk)
                ->get(['user_id', 'status', 'source'])
                ->each(function (CourseEnrollment $e) use (&$existing) {
                    $existing[(int) $e->user_id] = $e;
                });
        }

        $new = $reactivate = $fromSelf = [];
        $already = 0;
        foreach (array_keys($people) as $userId) {
            $e = $existing[$userId] ?? null;

            if ($e === null) {
                $new[] = $userId;
            } elseif ($e->status === CourseEnrollmentStatus::Cancelled) {
                $reactivate[] = $userId;
            } elseif ($e->isSelfStarted()) {
                $fromSelf[] = $userId;
            } else {
                $already++;
            }
        }

        return [
            'new' => $new,
            'reactivate' => $reactivate,
            'from_self' => $fromSelf,
            'counts' => [
                'reaches' => count($people),
                'new' => count($new) + count($fromSelf),
                'already' => $already,
                'reactivate' => count($reactivate),
            ],
        ];
    }

    /**
     * @param  array<int, int>  $userIds
     * @param  array<int, ?string>  $people
     */
    private function insertNew(Course $course, CourseAssignment $assignment, array $userIds, array $people, string $dueDate): void
    {
        $requiredTotal = CourseLesson::query()->where('course_id', $course->id)->where('is_required', true)->count();
        $now = now();

        foreach (array_chunk($userIds, self::BATCH) as $chunk) {
            CourseEnrollment::query()->insert(array_map(fn (int $userId) => [
                'course_id' => $course->id,
                'user_id' => $userId,
                'assignment_id' => $assignment->id,
                'store_code' => $people[$userId],
                'due_date' => $dueDate,
                'status' => CourseEnrollmentStatus::NotStarted->value,
                'required_total' => $requiredTotal,
                'required_done' => 0,
                'progress_percent' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ], $chunk));
        }
    }

    /**
     * A cancelled enrollment comes back with what it had: its progress rows
     * were never touched. Its numbers are recounted against today's lessons,
     * which may complete it on the spot.
     *
     * @param  array<int, int>  $userIds
     * @param  array<int, ?string>  $people
     */
    private function reactivate(CourseAssignment $assignment, array $userIds, array $people, string $dueDate): void
    {
        foreach (array_chunk($userIds, self::BATCH) as $chunk) {
            $rows = CourseEnrollment::query()
                ->where('course_id', $assignment->course_id)
                ->whereIn('user_id', $chunk)
                ->lockForUpdate()
                ->get();

            foreach ($rows as $enrollment) {
                $enrollment->fill([
                    'assignment_id' => $assignment->id,
                    'source' => CourseEnrollmentSource::Assigned,
                    'store_code' => $people[$enrollment->user_id],
                    'due_date' => $dueDate,
                    'status' => $enrollment->started_at ? CourseEnrollmentStatus::InProgress : CourseEnrollmentStatus::NotStarted,
                    'cancelled_at' => null,
                    'reminded_soon_at' => null,
                    'reminded_overdue_at' => null,
                ]);

                // completed_at is left as it was: if they still have everything
                // done, recalculate() completes them on their ORIGINAL date.
                $this->progress->recalculate($enrollment, activity: false);

                // ...and if the course gained a lesson they have not done, that
                // old date no longer describes them.
                if ($enrollment->status !== CourseEnrollmentStatus::Completed && $enrollment->completed_at !== null) {
                    $enrollment->completed_at = null;
                    $enrollment->save();
                }
            }
        }
    }

    /**
     * Started from the library, now assigned: same enrollment, same progress
     * and status (a completed one stays completed), now with this assignment's
     * due date and the store this assignment found them at.
     *
     * @param  array<int, int>  $userIds
     * @param  array<int, ?string>  $people
     */
    private function takeOverSelfStarted(CourseAssignment $assignment, array $userIds, array $people, string $dueDate): void
    {
        // One UPDATE per store, not per person.
        $byStore = [];
        foreach ($userIds as $userId) {
            $byStore[$people[$userId] ?? ''][] = $userId;
        }

        foreach ($byStore as $store => $ids) {
            foreach (array_chunk($ids, self::BATCH) as $chunk) {
                CourseEnrollment::query()
                    ->where('course_id', $assignment->course_id)
                    ->whereIn('user_id', $chunk)
                    ->where('source', CourseEnrollmentSource::Self_->value)
                    ->update([
                        'assignment_id' => $assignment->id,
                        'source' => CourseEnrollmentSource::Assigned->value,
                        'store_code' => $store === '' ? null : $store,
                        'due_date' => $dueDate,
                        'reminded_soon_at' => null,
                        'reminded_overdue_at' => null,
                        'updated_at' => now(),
                    ]);
            }
        }
    }

    /**
     * One more attempt at a quiz of THIS course. The progress row is created
     * if the person has not opened the quiz yet, so the grant is waiting.
     */
    private function grantExtraAttempt(CourseEnrollment $enrollment, int $lessonId): void
    {
        $lesson = CourseLesson::query()->where('course_id', $enrollment->course_id)->find($lessonId);

        if (! $lesson || ! $lesson->isQuiz()) {
            throw ValidationException::withMessages([
                'extra_attempt_lesson_id' => 'That is not a quiz of this course.',
            ]);
        }

        $row = LessonProgress::query()->lockForUpdate()->firstOrCreate(
            ['enrollment_id' => $enrollment->id, 'lesson_id' => $lesson->id],
            ['user_id' => $enrollment->user_id],
        );

        $row->increment('extra_attempts');
    }
}
