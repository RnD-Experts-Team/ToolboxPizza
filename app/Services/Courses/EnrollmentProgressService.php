<?php

namespace App\Services\Courses;

use App\Enums\CourseEnrollmentStatus;
use App\Models\CourseEnrollment;
use App\Models\CourseLesson;
use App\Models\LessonProgress;

/**
 * The ONE writer of an enrollment's summary columns - the row every report
 * reads. Called when a lesson completes, when a quiz attempt is submitted
 * (Phase 5), and by RecalculateCourseEnrollmentsJob when a published course's
 * required lessons change.
 *
 * The caller holds the row lock (lockForUpdate inside a transaction).
 *
 * Completion never reverts: a completed or cancelled enrollment keeps its
 * status whatever the numbers say now.
 */
class EnrollmentProgressService
{
    /**
     * @param  bool  $activity  true when the learner just did something (sets
     *                          last_activity_at / started_at and moves a
     *                          not-started row to in progress); false for a
     *                          background recount after a course edit.
     */
    public function recalculate(CourseEnrollment $enrollment, bool $activity = true): CourseEnrollment
    {
        $liveLessons = CourseLesson::query()
            ->where('course_id', $enrollment->course_id)
            ->get(['id', 'is_required', 'type']);

        $requiredIds = $liveLessons->where('is_required', true)->pluck('id');
        $quizIds = $liveLessons->filter(fn (CourseLesson $l) => $l->isQuiz())->pluck('id');

        $rows = LessonProgress::query()
            ->where('enrollment_id', $enrollment->id)
            ->whereIn('lesson_id', $liveLessons->pluck('id'))
            ->get(['lesson_id', 'completed_at', 'best_score']);

        $done = $rows->whereIn('lesson_id', $requiredIds)->whereNotNull('completed_at')->count();
        $total = $requiredIds->count();
        $scores = $rows->whereIn('lesson_id', $quizIds)->whereNotNull('best_score')->pluck('best_score');

        $enrollment->required_total = $total;
        $enrollment->required_done = $done;
        $enrollment->progress_percent = $total === 0 ? 100 : intdiv($done * 100, $total);
        $enrollment->quiz_score = $scores->isEmpty() ? null : round((float) $scores->avg(), 2);

        if ($activity) {
            $enrollment->last_activity_at = now();
            $enrollment->started_at ??= now();
        }

        if ($enrollment->status->isOpen()) {
            if ($total > 0 && $done >= $total) {
                $enrollment->status = CourseEnrollmentStatus::Completed;
                // Kept if already set: someone who finished, was unassigned and
                // came back finished on their ORIGINAL date (on-time reports).
                $enrollment->completed_at ??= now();
            } elseif ($activity || $done > 0) {
                $enrollment->status = CourseEnrollmentStatus::InProgress;
            }
        }

        $enrollment->save();

        return $enrollment;
    }
}
