<?php

namespace App\Services\Courses;

use App\Enums\CourseEnrollmentStatus;
use App\Enums\CourseStatus;
use App\Exceptions\CourseException;
use App\Models\CourseEnrollment;
use App\Models\CourseLesson;
use App\Models\LessonProgress;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;

/**
 * Who may open what, for the learner.
 *
 *  - The course must be assigned to them (an active enrollment) and published.
 *    Anything else is a plain 404: a learner is never told a course exists.
 *  - Lessons unlock in order: one opens when every REQUIRED lesson before it
 *    is done. An optional lesson never locks the ones after it.
 *  - Once the whole course is completed, everything is open (free mode).
 *  - Someone who started a public course themselves, when that course is set
 *    to any order (public_in_order false): every lesson is open from the
 *    start. Seeking inside a video is still limited until they complete it.
 */
class LessonAccess
{
    public const DONE = 'done';

    public const OPEN = 'open';

    public const LOCKED = 'locked';

    /**
     * The learner's active enrollment in a published course, or 404.
     */
    public function enrollmentFor(User $user, int $courseId, bool $lock = false): CourseEnrollment
    {
        $enrollment = CourseEnrollment::query()
            ->where('course_id', $courseId)
            ->where('user_id', $user->id)
            ->where('status', '!=', CourseEnrollmentStatus::Cancelled->value)
            ->whereHas('course', fn ($q) => $q->where('status', CourseStatus::Published->value))
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->first();

        if ($enrollment === null) {
            throw (new ModelNotFoundException)->setModel(CourseEnrollment::class);
        }

        return $enrollment;
    }

    /**
     * The learner routes name only the lesson (lessons/{lessonId}/...): the
     * course is the lesson's own. A removed lesson, or one of a course the
     * learner is not on, is a 404 - same as any course they may not see.
     *
     * @return array{0: CourseEnrollment, 1: CourseLesson}
     */
    public function forLearner(User $user, int $lessonId, bool $lock = false): array
    {
        $lesson = CourseLesson::query()->find($lessonId);
        if ($lesson === null) {
            throw (new ModelNotFoundException)->setModel(CourseLesson::class);
        }

        return [$this->enrollmentFor($user, (int) $lesson->course_id, $lock), $lesson];
    }

    /**
     * A live lesson of this course, or 404.
     */
    public function lessonOf(CourseEnrollment $enrollment, int $lessonId): CourseLesson
    {
        return CourseLesson::query()->where('course_id', $enrollment->course_id)->findOrFail($lessonId);
    }

    public function isFreeMode(CourseEnrollment $enrollment): bool
    {
        return $enrollment->status === CourseEnrollmentStatus::Completed;
    }

    /** Self-started, in a course its builder set to any order. */
    public function isAnyOrder(CourseEnrollment $enrollment): bool
    {
        return $enrollment->isSelfStarted()
            && $enrollment->loadMissing('course')->course?->public_in_order === false;
    }

    /**
     * Every live lesson's state, in order: lesson id => [state, blocking lesson id].
     *
     * @param  Collection<int, CourseLesson>  $lessons  the course's live lessons, in order
     * @param  array<int, int>  $doneIds
     * @return array<int, array{state: string, blocking_lesson_id: ?int}>
     */
    public function states(CourseEnrollment $enrollment, Collection $lessons, array $doneIds): array
    {
        $done = array_flip($doneIds);
        $free = $this->isFreeMode($enrollment) || $this->isAnyOrder($enrollment);
        $blocking = null;   // the first required lesson not done yet, so far

        $states = [];
        foreach ($lessons as $lesson) {
            $state = isset($done[$lesson->id]) ? self::DONE : (($free || $blocking === null) ? self::OPEN : self::LOCKED);
            $states[$lesson->id] = [
                'state' => $state,
                'blocking_lesson_id' => $state === self::LOCKED ? $blocking : null,
            ];

            if ($blocking === null && $lesson->is_required && ! isset($done[$lesson->id])) {
                $blocking = $lesson->id;
            }
        }

        return $states;
    }

    /**
     * Refuses a lesson that is not open yet.
     *
     * @throws CourseException LESSON_LOCKED with the lesson to finish first
     */
    public function assertOpen(CourseEnrollment $enrollment, CourseLesson $lesson): void
    {
        $lessons = CourseLesson::query()->where('course_id', $enrollment->course_id)
            ->orderBy('position')->orderBy('id')->get(['id', 'is_required', 'position']);

        $state = $this->states($enrollment, $lessons, $this->doneLessonIds($enrollment))[$lesson->id] ?? null;

        if ($state !== null && $state['state'] === self::LOCKED) {
            throw CourseException::lessonLocked((int) $state['blocking_lesson_id']);
        }
    }

    /**
     * @return array<int, int>
     */
    public function doneLessonIds(CourseEnrollment $enrollment): array
    {
        return LessonProgress::query()
            ->where('enrollment_id', $enrollment->id)
            ->whereNotNull('completed_at')
            ->pluck('lesson_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** The live lesson after this one, or null at the end. */
    public function nextLessonId(CourseLesson $lesson): ?int
    {
        $ids = CourseLesson::query()->where('course_id', $lesson->course_id)
            ->orderBy('position')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();

        $at = array_search((int) $lesson->id, $ids, true);

        return ($at !== false && isset($ids[$at + 1])) ? (int) $ids[$at + 1] : null;
    }
}
