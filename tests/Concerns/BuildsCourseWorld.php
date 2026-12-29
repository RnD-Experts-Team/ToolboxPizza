<?php

namespace Tests\Concerns;

use App\Enums\CourseEnrollmentStatus;
use App\Enums\CourseLessonType;
use App\Enums\CourseStatus;
use App\Enums\QuizQuestionType;
use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\CourseEnrollment;
use App\Models\CourseLesson;
use App\Models\CourseVideo;
use App\Models\LessonProgress;
use App\Models\Store;
use App\Models\User;
use App\Models\UserStoreRole;

/**
 * Stores, people, courses with video and quiz lessons, and enrollments in one
 * place - the course module's test world.
 *
 * Like the ticket and workbook worlds, replicated rows (users, stores, store
 * grants) are created explicitly with supplied ids, because production never
 * mints them either.
 */
trait BuildsCourseWorld
{
    protected Store $store;

    protected Store $otherStore;

    /** HQ person who builds and assigns courses. */
    protected User $trainer;

    protected function buildCourseWorld(): void
    {
        $this->store = Store::query()->create([
            'id' => 1, 'store_number' => '03795-00001', 'name' => 'Downtown',
        ]);

        $this->otherStore = Store::query()->create([
            'id' => 2, 'store_number' => '03795-00002', 'name' => 'Uptown',
        ]);

        $this->trainer = $this->makeUser(9001, 'Trainer');
    }

    protected function makeUser(int $id, string $name = 'User'): User
    {
        return User::query()->create([
            'id' => $id, 'name' => "{$name} {$id}", 'email' => "u{$id}@example.com",
        ]);
    }

    /**
     * Named by store CODE; saved as that store's id. `all` is an unscoped grant.
     */
    protected function grantStore(User $user, ?string $storeCode = null, string $role = 'crew', bool $active = true): UserStoreRole
    {
        return UserStoreRole::query()->create([
            'id' => random_int(100000, 9999999),
            'user_id' => $user->id,
            'store_id' => GrantStore::id($storeCode ?? $this->store->store_number),
            'role_name' => $role,
            'active' => $active,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function makeCourse(CourseStatus $status = CourseStatus::Published, array $attributes = []): Course
    {
        return Course::query()->create($attributes + [
            'title' => 'Food safety basics',
            'description' => 'Wash hands, check temperatures.',
            'status' => $status,
            'created_by' => $this->trainer->id,
        ]);
    }

    protected function addVideoLesson(Course $course, int $durationSeconds = 600, bool $required = true, ?string $title = null): CourseLesson
    {
        $video = CourseVideo::query()->create([
            'path' => 'course-videos/'.bin2hex(random_bytes(8)).'.mp4',
            'file_name' => 'lesson.mp4',
            'mime_type' => 'video/mp4',
            'size_bytes' => 10_000_000,
            'duration_seconds' => $durationSeconds,
            'width' => 1280,
            'height' => 720,
        ]);

        return CourseLesson::query()->create([
            'course_id' => $course->id,
            'type' => CourseLessonType::Video,
            'title' => $title ?? 'Video '.($this->nextPosition($course)),
            'position' => $this->nextPosition($course),
            'is_required' => $required,
            'video_id' => $video->id,
        ]);
    }

    /**
     * Questions as [type, points, [[text, is_correct], ...]]. The default is one
     * single-choice question worth 1 point with one right and one wrong option.
     *
     * @param  array<int, array{0: QuizQuestionType, 1: int, 2: array<int, array{0: string, 1: bool}>}>|null  $questions
     */
    protected function addQuizLesson(
        Course $course,
        ?array $questions = null,
        bool $required = true,
        int $passPercent = 80,
        int $maxAttempts = 3,
    ): CourseLesson {
        $lesson = CourseLesson::query()->create([
            'course_id' => $course->id,
            'type' => CourseLessonType::Quiz,
            'title' => 'Quiz '.$this->nextPosition($course),
            'position' => $this->nextPosition($course),
            'is_required' => $required,
            'pass_percent' => $passPercent,
            'max_attempts' => $maxAttempts,
        ]);

        $questions ??= [[QuizQuestionType::Single, 1, [['Right', true], ['Wrong', false]]]];

        foreach ($questions as $q => [$type, $points, $options]) {
            $question = $lesson->questions()->create([
                'type' => $type,
                'text' => 'Question '.($q + 1),
                'points' => $points,
                'position' => $q + 1,
            ]);

            foreach ($options as $o => [$text, $isCorrect]) {
                $question->options()->create([
                    'text' => $text,
                    'is_correct' => $isCorrect,
                    'position' => $o + 1,
                ]);
            }
        }

        return $lesson;
    }

    /**
     * A people-mode assignment row, the parent every enrollment needs.
     *
     * @param  array<int, int>  $userIds
     */
    protected function makeAssignment(Course $course, array $userIds = [], ?string $dueDate = null): CourseAssignment
    {
        $assignment = CourseAssignment::query()->create([
            'course_id' => $course->id,
            'audience' => 'people',
            'due_date' => $dueDate ?? now('UTC')->addDays(7)->toDateString(),
            'created_count' => count($userIds),
            'assigned_by' => $this->trainer->id,
        ]);

        $assignment->recordTargets($userIds, [], []);

        return $assignment;
    }

    protected function enroll(
        User $user,
        Course $course,
        CourseEnrollmentStatus $status = CourseEnrollmentStatus::NotStarted,
        ?string $dueDate = null,
        ?string $storeCode = null,
    ): CourseEnrollment {
        $dueDate ??= now('UTC')->addDays(7)->toDateString();
        $assignment = $this->makeAssignment($course, [$user->id], $dueDate);

        return CourseEnrollment::query()->create([
            'course_id' => $course->id,
            'user_id' => $user->id,
            'assignment_id' => $assignment->id,
            'store_code' => $storeCode ?? $this->store->store_number,
            'due_date' => $dueDate,
            'status' => $status,
            'required_total' => $course->requiredLessons()->count(),
            'completed_at' => $status === CourseEnrollmentStatus::Completed ? now('UTC') : null,
            'cancelled_at' => $status === CourseEnrollmentStatus::Cancelled ? now('UTC') : null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function progressFor(CourseEnrollment $enrollment, CourseLesson $lesson, array $attributes = []): LessonProgress
    {
        return LessonProgress::query()->create($attributes + [
            'enrollment_id' => $enrollment->id,
            'lesson_id' => $lesson->id,
            'user_id' => $enrollment->user_id,
        ]);
    }

    private function nextPosition(Course $course): int
    {
        return (int) CourseLesson::withTrashed()->where('course_id', $course->id)->max('position') + 1;
    }
}
