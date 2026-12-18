<?php

namespace Tests\Feature\Courses;

use App\Enums\CourseEnrollmentStatus;
use App\Enums\CourseStatus;
use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\LessonProgress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsCourseWorld;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * HQ's hand on one enrollment: move the due date, grant an extra quiz attempt,
 * unassign.
 */
class CourseEnrollmentManageTest extends TestCase
{
    use BuildsCourseWorld, FakesAuthServer, RefreshDatabase;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildCourseWorld();
        $this->fakeAuthServer($this->trainer);
        $this->course = $this->makeCourse(CourseStatus::Published);
    }

    public function test_moving_the_due_date_re_arms_both_reminders(): void
    {
        $enrollment = $this->enroll($this->makeUser(1), $this->course, CourseEnrollmentStatus::InProgress);
        $enrollment->update(['reminded_soon_at' => now(), 'reminded_overdue_at' => now()]);
        $later = now('UTC')->addDays(20)->toDateString();

        $this->postJson("/api/v1/course-enrollments/{$enrollment->id}", ['due_date' => $later], $this->headers())
            ->assertOk()
            ->assertJsonPath('data.due_date', $later)
            ->assertJsonPath('data.is_overdue', false)
            ->assertJsonPath('data.user.id', 1);

        $enrollment->refresh();
        $this->assertNull($enrollment->reminded_soon_at);
        $this->assertNull($enrollment->reminded_overdue_at);
    }

    public function test_an_extra_attempt_is_waiting_even_before_the_quiz_is_opened(): void
    {
        $quiz = $this->addQuizLesson($this->course);
        $enrollment = $this->enroll($this->makeUser(1), $this->course);

        $this->postJson("/api/v1/course-enrollments/{$enrollment->id}", ['extra_attempt_lesson_id' => $quiz->id], $this->headers())->assertOk();
        $this->postJson("/api/v1/course-enrollments/{$enrollment->id}", ['extra_attempt_lesson_id' => $quiz->id], $this->headers())->assertOk();

        $this->assertSame(2, LessonProgress::query()->where('enrollment_id', $enrollment->id)->where('lesson_id', $quiz->id)->value('extra_attempts'));
    }

    public function test_an_extra_attempt_must_be_for_a_quiz_of_this_course(): void
    {
        $video = $this->addVideoLesson($this->course);
        $foreignQuiz = $this->addQuizLesson($this->makeCourse());
        $enrollment = $this->enroll($this->makeUser(1), $this->course);

        foreach ([$video->id, $foreignQuiz->id, 999] as $lessonId) {
            $this->postJson("/api/v1/course-enrollments/{$enrollment->id}", ['extra_attempt_lesson_id' => $lessonId], $this->headers())
                ->assertUnprocessable()->assertJsonValidationErrors('extra_attempt_lesson_id');
        }
    }

    public function test_a_past_due_date_is_refused(): void
    {
        $enrollment = $this->enroll($this->makeUser(1), $this->course);

        $this->postJson("/api/v1/course-enrollments/{$enrollment->id}", ['due_date' => now('UTC')->subDay()->toDateString()], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('due_date');
    }

    public function test_unassigning_someone_who_never_started_deletes_the_row(): void
    {
        $enrollment = $this->enroll($this->makeUser(1), $this->course);

        $this->deleteJson("/api/v1/course-enrollments/{$enrollment->id}", [], $this->headers())
            ->assertOk()->assertJsonPath('data.result', 'deleted');

        $this->assertModelMissing($enrollment);
    }

    public function test_unassigning_someone_who_started_or_finished_cancels_and_keeps_history(): void
    {
        $lesson = $this->addVideoLesson($this->course);

        foreach ([CourseEnrollmentStatus::InProgress, CourseEnrollmentStatus::Completed] as $i => $status) {
            $enrollment = $this->enroll($this->makeUser($i + 1), $this->course, $status);
            $this->progressFor($enrollment, $lesson, ['watched_seconds' => 100]);

            $this->deleteJson("/api/v1/course-enrollments/{$enrollment->id}", [], $this->headers())
                ->assertOk()->assertJsonPath('data.result', 'cancelled');

            $enrollment->refresh();
            $this->assertSame(CourseEnrollmentStatus::Cancelled, $enrollment->status);
            $this->assertNotNull($enrollment->cancelled_at);
            $this->assertSame(100, $enrollment->lessonProgress()->first()->watched_seconds);
        }
    }

    public function test_a_granted_attempt_counts_as_history_so_the_row_is_cancelled_not_deleted(): void
    {
        $quiz = $this->addQuizLesson($this->course);
        $enrollment = $this->enroll($this->makeUser(1), $this->course);
        $this->postJson("/api/v1/course-enrollments/{$enrollment->id}", ['extra_attempt_lesson_id' => $quiz->id], $this->headers())->assertOk();

        $this->deleteJson("/api/v1/course-enrollments/{$enrollment->id}", [], $this->headers())
            ->assertJsonPath('data.result', 'cancelled');
    }

    public function test_a_cancelled_enrollment_cannot_be_edited_or_cancelled_again(): void
    {
        $enrollment = $this->enroll($this->makeUser(1), $this->course, CourseEnrollmentStatus::Cancelled);

        $this->postJson("/api/v1/course-enrollments/{$enrollment->id}", ['due_date' => now('UTC')->addDay()->toDateString()], $this->headers())
            ->assertStatus(409)->assertJsonPath('error.code', 'ENROLLMENT_NOT_ACTIVE');
        $this->deleteJson("/api/v1/course-enrollments/{$enrollment->id}", [], $this->headers())
            ->assertStatus(409)->assertJsonPath('error.code', 'ENROLLMENT_NOT_ACTIVE');
    }

    public function test_an_unknown_enrollment_is_404(): void
    {
        $this->postJson('/api/v1/course-enrollments/999', ['due_date' => now('UTC')->addDay()->toDateString()], $this->headers())->assertNotFound();
        $this->deleteJson('/api/v1/course-enrollments/999', [], $this->headers())->assertNotFound();
        $this->assertSame(0, CourseEnrollment::query()->count());
    }
}
