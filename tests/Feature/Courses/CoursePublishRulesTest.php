<?php

namespace Tests\Feature\Courses;

use App\Enums\CourseStatus;
use App\Models\CourseLesson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsCourseWorld;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * Publish, archive, restore - and the rule that a published course always
 * stays publishable.
 */
class CoursePublishRulesTest extends TestCase
{
    use BuildsCourseWorld, FakesAuthServer, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->buildCourseWorld();
        $this->fakeAuthServer($this->trainer);
    }

    private function setStatus(int $courseId, string $status): \Illuminate\Testing\TestResponse
    {
        return $this->postJson("/api/v1/courses/{$courseId}", ['status' => $status], $this->headers());
    }

    public function test_an_empty_course_cannot_be_published(): void
    {
        $course = $this->makeCourse(CourseStatus::Draft);

        $this->setStatus($course->id, 'published')
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'COURSE_NOT_READY')
            ->assertJsonPath('error.problems', [['problem' => 'no_lessons']]);

        $this->assertSame(CourseStatus::Draft, $course->fresh()->status);
    }

    public function test_a_course_with_only_optional_lessons_cannot_be_published(): void
    {
        $course = $this->makeCourse(CourseStatus::Draft);
        $this->addVideoLesson($course, required: false);

        $this->setStatus($course->id, 'published')
            ->assertUnprocessable()
            ->assertJsonPath('error.problems', [['problem' => 'no_required_lessons']]);
    }

    public function test_every_broken_lesson_is_named(): void
    {
        $course = $this->makeCourse(CourseStatus::Draft);
        $video = $this->addVideoLesson($course);
        $quiz = $this->addQuizLesson($course);
        $video->update(['video_id' => null]);
        $quiz->questions()->delete();

        $this->setStatus($course->id, 'published')->assertJsonPath('error.problems', [
            ['problem' => 'video_missing', 'lesson_id' => $video->id],
            ['problem' => 'quiz_without_questions', 'lesson_id' => $quiz->id],
        ]);
    }

    public function test_draft_publishes_archives_and_restores(): void
    {
        $course = $this->makeCourse(CourseStatus::Draft);
        $this->addVideoLesson($course);

        $this->setStatus($course->id, 'published')->assertOk()
            ->assertJsonPath('data.status', 'published')
            ->assertJsonPath('data.allowed_transitions', ['archived']);
        $this->setStatus($course->id, 'archived')->assertOk()
            ->assertJsonPath('data.status', 'archived')
            ->assertJsonPath('data.is_editable', false);
        $this->setStatus($course->id, 'published')->assertOk()->assertJsonPath('data.status', 'published');
    }

    public function test_nothing_goes_back_to_draft_and_the_answer_lists_what_is_allowed(): void
    {
        $course = $this->makeCourse(CourseStatus::Published);
        $this->addVideoLesson($course);

        $this->setStatus($course->id, 'draft')
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'COURSE_STATUS_TRANSITION')
            ->assertJsonPath('error.allowed', ['archived']);

        $draft = $this->makeCourse(CourseStatus::Draft);
        $this->setStatus($draft->id, 'archived')->assertStatus(409)->assertJsonPath('error.allowed', ['published']);
    }

    public function test_sending_the_current_status_again_is_harmless(): void
    {
        $course = $this->makeCourse(CourseStatus::Draft);

        $this->postJson("/api/v1/courses/{$course->id}", ['status' => 'draft', 'title' => 'Renamed'], $this->headers())
            ->assertOk()->assertJsonPath('data.title', 'Renamed');
    }

    public function test_an_archived_course_is_read_only_until_restored(): void
    {
        $course = $this->makeCourse(CourseStatus::Archived);
        $lesson = $this->addVideoLesson($course);

        $this->postJson("/api/v1/courses/{$course->id}", ['title' => 'x'], $this->headers())
            ->assertStatus(409)->assertJsonPath('error.code', 'COURSE_ARCHIVED');
        $this->postJson("/api/v1/courses/{$course->id}/lessons", [
            'type' => 'quiz', 'title' => 'Q',
            'questions' => [['type' => 'single', 'text' => '?', 'options' => [['text' => 'a', 'is_correct' => true], ['text' => 'b', 'is_correct' => false]]]],
        ], $this->headers())->assertStatus(409)->assertJsonPath('error.code', 'COURSE_ARCHIVED');
        $this->postJson("/api/v1/courses/{$course->id}/lessons/{$lesson->id}", ['title' => 'x'], $this->headers())
            ->assertStatus(409)->assertJsonPath('error.code', 'COURSE_ARCHIVED');
        $this->deleteJson("/api/v1/courses/{$course->id}/lessons/{$lesson->id}", [], $this->headers())
            ->assertStatus(409)->assertJsonPath('error.code', 'COURSE_ARCHIVED');

        // Restoring and editing in the same request is allowed.
        $this->postJson("/api/v1/courses/{$course->id}", ['status' => 'published', 'title' => 'Back'], $this->headers())
            ->assertOk()->assertJsonPath('data.title', 'Back')->assertJsonPath('data.status', 'published');
    }

    public function test_a_published_course_cannot_lose_its_last_lesson_or_last_required_lesson(): void
    {
        $course = $this->makeCourse(CourseStatus::Published);
        $required = $this->addVideoLesson($course);
        $optional = $this->addVideoLesson($course, required: false);

        $this->postJson("/api/v1/courses/{$course->id}/lessons/{$required->id}", ['is_required' => false], $this->headers())
            ->assertUnprocessable()->assertJsonPath('error.code', 'COURSE_NOT_READY');
        $this->assertTrue($required->fresh()->is_required);

        $this->deleteJson("/api/v1/courses/{$course->id}/lessons/{$required->id}", [], $this->headers())
            ->assertUnprocessable()->assertJsonPath('error.problems', [['problem' => 'no_required_lessons']]);
        $this->assertNull($required->fresh()->deleted_at);

        // The optional one can go.
        $this->deleteJson("/api/v1/courses/{$course->id}/lessons/{$optional->id}", [], $this->headers())->assertNoContent();

        // A draft may be emptied freely.
        $draft = $this->makeCourse(CourseStatus::Draft);
        $only = $this->addVideoLesson($draft);
        $this->deleteJson("/api/v1/courses/{$draft->id}/lessons/{$only->id}", [], $this->headers())->assertNoContent();
        $this->assertSame(0, CourseLesson::query()->where('course_id', $draft->id)->count());
    }
}
