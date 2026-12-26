<?php

namespace App\Services\Courses;

use App\Enums\CourseEnrollmentStatus;
use App\Models\CourseEnrollment;
use App\Models\CourseLesson;
use App\Models\LessonProgress;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Records what a learner watched, and decides - on the server - whether it
 * counts. The player is never trusted:
 *
 *  1. NO SEEKING FORWARD. A watched segment may start at most
 *     `seek_tolerance_seconds` past the furthest point already reached;
 *     anything that starts later is a jump and is ignored.
 *  2. 1x SPEED ONLY. The NEW seconds accepted in one report (past the furthest
 *     point already saved) can never exceed the real time since the previous
 *     report (+ tolerance). Faster playback, or a forged report, is cut down to
 *     real time. Seconds already saved cost nothing: a player whose last answer
 *     was lost sends them again.
 *  3. COMPLETION at `completion_threshold` (90%) of the video, set once and
 *     never cleared.
 *
 * Because of 1 and 2, "watched" is simply the furthest point reached
 * (max_position): no list of watched parts is kept.
 *
 * Rejected seconds are never an error - the reply says how many were ignored,
 * and the row keeps the tally (skip_attempts, ignored_seconds) for the reports.
 *
 * The clock starts at the previous report. The player sends an empty report
 * ({segments: []}) when playback starts, so the first real report has a clock
 * to be measured against. Without one, at most `first_report_grace_seconds`
 * of that first report are credited (once per lesson).
 *
 * Once the whole course is completed (free mode) nothing is measured: only the
 * resume point is kept.
 *
 * Locks: the enrollment row first, always - one person's reports run one at a
 * time, and QuizService takes the same lock first, so the two never deadlock.
 */
class LessonProgressService
{
    public function __construct(
        private readonly LessonAccess $access,
        private readonly EnrollmentProgressService $enrollments,
    ) {}

    /**
     * @param  array<int, mixed>  $segments  [[start, end], ...] in seconds of the video
     * @return array<string, mixed>
     */
    public function record(User $user, int $lessonId, array $segments, float $position): array
    {
        return DB::transaction(function () use ($user, $lessonId, $segments, $position) {
            [$enrollment, $lesson] = $this->access->forLearner($user, $lessonId, lock: true);

            if (! $lesson->isVideo() || $lesson->video === null) {
                throw (new ModelNotFoundException)->setModel(CourseLesson::class);
            }

            $free = $this->access->isFreeMode($enrollment);
            if (! $free) {
                $this->access->assertOpen($enrollment, $lesson);
            }

            $progress = LessonProgress::query()->firstOrCreate(
                ['enrollment_id' => $enrollment->id, 'lesson_id' => $lesson->id],
                ['user_id' => $user->id],
            );

            $duration = max(1, (int) $lesson->video->duration_seconds);
            $position = (int) floor(max(0, min($position, $duration)));

            if ($free) {
                $progress->last_position = $position;
                $progress->save();

                return $this->reply($enrollment, $lesson, $progress, ignored: 0, completedNow: false);
            }

            [$accepted, $ignored] = $this->accept($progress, $segments, $duration);

            // Watched = the furthest point reached at real speed. A jump ahead is
            // never credited, so everything before that point was played (small
            // gaps up to the seek tolerance aside). Rewatching an earlier part
            // moves nothing: only pushing the furthest point forward counts.
            $progress->max_position = max($progress->max_position, ReportedSegments::end($accepted));
            $progress->watched_seconds = $progress->max_position;
            $progress->percent = min(100, intdiv($progress->max_position * 100, $duration));
            // Resume where they were, but never past what they may reach.
            $progress->last_position = min($position, $progress->max_position);

            // Kept, not only refused: the report shows HQ who tried to skip or
            // speed up, and by how much.
            if ($ignored > 0) {
                $progress->skip_attempts++;
                $progress->ignored_seconds += $ignored;
            }

            // The clock moves on an empty "play" report (that starts it) or when
            // something was credited. A report refused ENTIRELY (a jump, junk)
            // leaves it alone: otherwise a refused report that won the row lock
            // would spend the real time a genuine report arriving just after
            // it - out of order, on a retry - is entitled to.
            if ($segments === [] || $accepted !== []) {
                $progress->last_progress_at = now();
            }

            $completedNow = false;
            if ($progress->completed_at === null && $progress->percent >= (int) config('toolbox.courses.completion_threshold')) {
                $progress->completed_at = now();
                $completedNow = true;
            }

            $progress->save();

            if ($completedNow) {
                $this->enrollments->recalculate($enrollment, activity: true);
            } else {
                $this->touch($enrollment);
            }

            return $this->reply($enrollment, $lesson, $progress, $ignored, $completedNow);
        });
    }

    /**
     * Applies the two rules to the reported segments.
     *
     * @param  array<int, mixed>  $segments
     * @return array{0: array<int, array{0: int, 1: int}>, 1: int} [accepted, ignored seconds]
     */
    private function accept(LessonProgress $progress, array $segments, int $duration): array
    {
        $seekTolerance = (int) config('toolbox.courses.seek_tolerance_seconds');

        $budget = $progress->last_progress_at === null
            ? (int) config('toolbox.courses.first_report_grace_seconds')
            : max(0, now()->getTimestamp() - $progress->last_progress_at->getTimestamp())
                + (int) config('toolbox.courses.wallclock_tolerance_seconds');

        $saved = (int) $progress->max_position;
        $reach = $saved + $seekTolerance;

        $clean = ReportedSegments::clamp($segments, 0, $duration);
        usort($clean, fn (array $a, array $b) => $a[0] <=> $b[0]);

        $accepted = [];
        $ignored = 0;

        foreach ($clean as [$start, $end]) {
            if ($start > $reach) {
                $ignored += $end - $start;   // a jump forward

                continue;
            }

            // Only seconds past the saved point spend real time. When an answer is
            // lost the player sends the saved seconds again with the new ones;
            // charging for them twice would refuse the new ones, on every report.
            $new = max(0, $end - max($start, $saved));
            $credited = min($new, $budget);
            $budget -= $credited;
            $ignored += $new - $credited;   // faster than real time
            $end -= $new - $credited;

            if ($end > $start) {
                $accepted[] = [$start, $end];
                $saved = max($saved, $end);
                $reach = max($reach, $end + $seekTolerance);
            }
        }

        return [$accepted, $ignored];
    }

    /** Any report is activity: started, and in progress from now on. */
    private function touch(CourseEnrollment $enrollment): void
    {
        $enrollment->last_activity_at = now();
        $enrollment->started_at ??= now();

        if ($enrollment->status === CourseEnrollmentStatus::NotStarted) {
            $enrollment->status = CourseEnrollmentStatus::InProgress;
        }

        $enrollment->save();
    }

    /**
     * @return array<string, mixed>
     */
    private function reply(CourseEnrollment $enrollment, CourseLesson $lesson, LessonProgress $progress, int $ignored, bool $completedNow): array
    {
        $free = $this->access->isFreeMode($enrollment);

        return [
            'lesson_id' => $lesson->id,
            'percent' => $progress->percent,
            'completed' => $progress->completed_at !== null,
            'completed_now' => $completedNow,
            'watched_seconds' => $progress->watched_seconds,
            'max_position' => $progress->max_position,
            'resume_at' => $progress->last_position,
            // The player's seek bar stops here (null = no limit, free mode).
            'seek_limit' => $free ? null : $progress->max_position + (int) config('toolbox.courses.seek_tolerance_seconds'),
            'ignored_seconds' => $ignored,
            'next_lesson_id' => $this->access->nextLessonId($lesson),
            'course' => [
                'status' => $enrollment->status->value,
                'progress_percent' => $enrollment->progress_percent,
                'required_done' => $enrollment->required_done,
                'required_total' => $enrollment->required_total,
            ],
        ];
    }
}
