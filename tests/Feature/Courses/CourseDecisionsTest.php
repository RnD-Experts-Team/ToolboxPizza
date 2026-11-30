<?php

namespace Tests\Feature\Courses;

use App\Enums\CourseEnrollmentStatus;
use App\Enums\CourseStatus;
use App\Models\Course;
use App\Models\CourseLesson;
use App\Models\LessonProgress;
use App\Models\ToolboxOutboxEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsCourseWorld;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * Locked decisions that no other file proves directly. Each test names the
 * decision it holds in place.
 */
class CourseDecisionsTest extends TestCase
{
    use BuildsCourseWorld, FakesAuthServer, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->buildCourseWorld();
    }

    /** Decision: video and quiz lessons only - no PDF, nothing else. */
    public function test_only_video_and_quiz_lessons_exist(): void
    {
        $this->fakeAuthServer($this->trainer);
        $course = $this->makeCourse(CourseStatus::Draft);

        foreach (['pdf', 'document', 'link'] as $type) {
            $this->postJson("/api/v1/courses/{$course->id}/lessons", ['type' => $type, 'title' => 'x'], $this->headers())
                ->assertUnprocessable()->assertJsonValidationErrors('type');
        }
    }

    /** Decision: no limit on video size - a 50 GB upload passes validation. */
    public function test_there_is_no_video_size_limit(): void
    {
        $this->fakeAuthServer($this->trainer);
        $course = $this->makeCourse(CourseStatus::Draft);

        // It fails only because its chunks were never sent - not on its size.
        $this->postJson("/api/v1/courses/{$course->id}/lessons", [
            'type' => 'video', 'title' => 'Huge', 'upload_id' => (string) Str::uuid(), 'file_name' => 'huge.mp4',
            'total_size' => 50 * 1024 ** 3, 'total_chunks' => 10_000, 'duration_seconds' => 21_600,
        ], $this->headers())->assertUnprocessable()->assertJsonPath('error.code', 'VIDEO_UPLOAD_INCOMPLETE');
    }

    /** Decision: the completion threshold is fixed system-wide - no per-course or per-lesson setting. */
    public function test_the_completion_threshold_is_not_a_course_setting(): void
    {
        $this->assertNotContains('completion_threshold', (new Course)->getFillable());
        $this->assertNotContains('completion_threshold', (new CourseLesson)->getFillable());
        $this->assertNotContains('seek_allowed', (new CourseLesson)->getFillable());
        $this->assertSame(90, config('toolbox.courses.completion_threshold'));
    }

    /** Decision: no notification to the manager (or anyone) when someone completes. */
    public function test_finishing_a_course_notifies_nobody(): void
    {
        config(['toolbox.courses.notifications.enabled' => true]);
        $course = $this->makeCourse(CourseStatus::Published);
        $quiz = $this->addQuizLesson($course);
        $learner = $this->makeUser(1);
        $this->enroll($learner, $course);
        $this->fakeAuthServer($learner);
        $question = $quiz->questions()->with('options')->first();

        $this->postJson("/api/v1/my/courses/{$course->id}/lessons/{$quiz->id}/quiz/attempts", [
            'attempt_no' => 1,
            'answers' => [$question->id => [$question->options->firstWhere('is_correct', true)->id]],
        ], $this->headers())->assertCreated()->assertJsonPath('data.course.status', 'completed');

        $this->assertSame(0, ToolboxOutboxEvent::query()->count());
    }

    /**
     * Decision: 1x only, even with requests sent IN PARALLEL. Two reports that
     * arrive together share one clock: the enrollment row lock makes them run
     * one after the other, and the second finds the first already spent the
     * real time. (The lock itself is exercised with two real processes on
     * MySQL - see docs/courses/PHASE_9_TESTS.md; SQLite in memory cannot.)
     */
    public function test_two_reports_at_the_same_moment_cannot_double_the_time(): void
    {
        $course = $this->makeCourse(CourseStatus::Published);
        $video = $this->addVideoLesson($course, durationSeconds: 600);
        $learner = $this->makeUser(1);
        $enrollment = $this->enroll($learner, $course);
        $this->fakeAuthServer($learner);
        $url = "/api/v1/my/courses/{$course->id}/lessons/{$video->id}/progress";

        $this->postJson($url, ['segments' => [], 'position' => 0], $this->headers())->assertOk();
        $this->travel(30)->seconds();

        // The cheat: claim 0-30 and 30-60 at the same instant, 30 s after play.
        $this->postJson($url, ['segments' => [[0, 30]], 'position' => 30], $this->headers())->assertJsonPath('data.ignored_seconds', 0);
        $this->postJson($url, ['segments' => [[30, 60]], 'position' => 60], $this->headers())->assertJsonPath('data.ignored_seconds', 25);

        $this->assertSame(35, LessonProgress::query()->where('enrollment_id', $enrollment->id)->value('watched_seconds'));
    }

    /** Decision: a cancelled learner and a never-assigned one see nothing (404, never 403). */
    public function test_not_enrolled_is_always_404_never_403(): void
    {
        $course = $this->makeCourse(CourseStatus::Published);
        $video = $this->addVideoLesson($course);
        $quiz = $this->addQuizLesson($course);
        $stranger = $this->makeUser(1);
        $this->fakeAuthServer($stranger);

        $this->getJson("/api/v1/my/courses/{$course->id}", $this->headers())->assertNotFound();
        $this->postJson("/api/v1/my/courses/{$course->id}/lessons/{$video->id}/progress", ['segments' => [], 'position' => 0], $this->headers())->assertNotFound();
        $this->postJson("/api/v1/my/courses/{$course->id}/lessons/{$quiz->id}/quiz/attempts", ['attempt_no' => 1, 'answers' => []], $this->headers())->assertNotFound();

        $this->enroll($stranger, $course, CourseEnrollmentStatus::Cancelled);
        $this->getJson("/api/v1/my/courses/{$course->id}", $this->headers())->assertNotFound();
    }
}
