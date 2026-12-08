<?php

namespace Tests\Feature\Courses;

use App\Enums\CourseEnrollmentStatus;
use App\Enums\CourseStatus;
use App\Jobs\RecalculateCourseEnrollmentsJob;
use App\Services\Courses\EnrollmentProgressService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsCourseWorld;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * When a published course's required lessons change, every open enrollment
 * is recounted - and completed people stay completed.
 */
class CourseRecalculateTest extends TestCase
{
    use BuildsCourseWorld, FakesAuthServer, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->buildCourseWorld();
        $this->fakeAuthServer($this->trainer);
    }

    public function test_structure_changes_on_a_published_course_queue_one_recount(): void
    {
        Queue::fake();
        $course = $this->makeCourse(CourseStatus::Published);
        $first = $this->addVideoLesson($course);
        $second = $this->addVideoLesson($course);

        $this->postJson("/api/v1/courses/{$course->id}/lessons", [
            'type' => 'quiz', 'title' => 'Q',
            'questions' => [['type' => 'single', 'text' => '?', 'options' => [
                ['text' => 'a', 'is_correct' => true], ['text' => 'b', 'is_correct' => false],
            ]]],
        ], $this->headers())->assertCreated();
        $this->postJson("/api/v1/courses/{$course->id}/lessons/{$second->id}", ['is_required' => false], $this->headers())->assertOk();
        $this->deleteJson("/api/v1/courses/{$course->id}/lessons/{$second->id}", [], $this->headers())->assertNoContent();

        // Three structural edits, ONE queued recount: the job is unique per
        // course while it waits.
        Queue::assertPushed(RecalculateCourseEnrollmentsJob::class, 1);
        Queue::assertPushed(RecalculateCourseEnrollmentsJob::class, fn ($job) => $job->courseId === $course->id);
    }

    public function test_each_structural_edit_asks_for_a_recount_and_a_title_change_does_not(): void
    {
        Queue::fake();
        $course = $this->makeCourse(CourseStatus::Published);
        $first = $this->addVideoLesson($course);
        $second = $this->addVideoLesson($course);
        $asked = fn () => Queue::pushed(RecalculateCourseEnrollmentsJob::class)->count();

        // Release the unique lock between edits, as a worker picking the job up would.
        $release = fn () => app(\Illuminate\Contracts\Cache\Repository::class)
            ->lock('laravel_unique_job:'.RecalculateCourseEnrollmentsJob::class.':'.$course->id)->forceRelease();

        $this->postJson("/api/v1/courses/{$course->id}/lessons/{$first->id}", ['title' => 'New'], $this->headers())->assertOk();
        $this->assertSame(0, $asked(), 'a title is not structural');

        $this->postJson("/api/v1/courses/{$course->id}/lessons/{$second->id}", ['is_required' => false], $this->headers())->assertOk();
        $this->assertSame(1, $asked());
        $release();

        $this->deleteJson("/api/v1/courses/{$course->id}/lessons/{$second->id}", [], $this->headers())->assertNoContent();
        $this->assertSame(2, $asked());
    }

    public function test_a_draft_has_no_enrollments_so_nothing_is_queued(): void
    {
        Queue::fake();
        $course = $this->makeCourse(CourseStatus::Draft);
        $lesson = $this->addVideoLesson($course);

        $this->postJson("/api/v1/courses/{$course->id}/lessons/{$lesson->id}", ['is_required' => false], $this->headers())->assertOk();

        Queue::assertNothingPushed();
    }

    public function test_the_recount_moves_open_people_and_never_reverts_completed(): void
    {
        $course = $this->makeCourse(CourseStatus::Published);
        $a = $this->addVideoLesson($course);
        $b = $this->addVideoLesson($course);

        $halfway = $this->enroll($this->makeUser(1), $course, CourseEnrollmentStatus::InProgress);
        $this->progressFor($halfway, $a, ['completed_at' => now()]);

        $notStarted = $this->enroll($this->makeUser(2), $course);

        $done = $this->enroll($this->makeUser(3), $course, CourseEnrollmentStatus::Completed);
        $this->progressFor($done, $a, ['completed_at' => now()]);
        $this->progressFor($done, $b, ['completed_at' => now()]);
        $done->update(['required_total' => 2, 'required_done' => 2, 'progress_percent' => 100]);

        // A third required lesson arrives.
        $this->addVideoLesson($course);
        (new RecalculateCourseEnrollmentsJob($course->id))->handle(app(EnrollmentProgressService::class));

        $halfway->refresh();
        $this->assertSame(3, $halfway->required_total);
        $this->assertSame(1, $halfway->required_done);
        $this->assertSame(33, $halfway->progress_percent);
        $this->assertSame(CourseEnrollmentStatus::InProgress, $halfway->status);

        $notStarted->refresh();
        $this->assertSame(3, $notStarted->required_total);
        $this->assertSame(CourseEnrollmentStatus::NotStarted, $notStarted->status, 'a recount is not activity');
        $this->assertNull($notStarted->started_at);

        $done->refresh();
        $this->assertSame(CourseEnrollmentStatus::Completed, $done->status, 'completed never reverts');
        $this->assertSame(2, $done->required_total, 'completed rows are left alone');
    }

    public function test_removing_the_last_missing_lesson_completes_the_person(): void
    {
        $course = $this->makeCourse(CourseStatus::Published);
        $a = $this->addVideoLesson($course);
        $b = $this->addVideoLesson($course);
        $enrollment = $this->enroll($this->makeUser(1), $course, CourseEnrollmentStatus::InProgress);
        $this->progressFor($enrollment, $a, ['completed_at' => now()]);

        $b->delete();
        (new RecalculateCourseEnrollmentsJob($course->id))->handle(app(EnrollmentProgressService::class));

        $enrollment->refresh();
        $this->assertSame(CourseEnrollmentStatus::Completed, $enrollment->status);
        $this->assertSame(100, $enrollment->progress_percent);
        $this->assertNotNull($enrollment->completed_at);
    }

    public function test_the_job_is_unique_per_course(): void
    {
        $job = new RecalculateCourseEnrollmentsJob(42);

        $this->assertSame('42', $job->uniqueId());
        // Released when processing starts, so an edit during a running recount is not lost.
        $this->assertInstanceOf(\Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing::class, $job);
    }
}
