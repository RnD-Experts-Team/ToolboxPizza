<?php

namespace Tests\Feature\Courses;

use App\Enums\CourseEnrollmentStatus;
use App\Models\CourseEnrollment;
use App\Models\User;
use App\Services\Courses\CourseVideoUploadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsCourseWorld;
use Tests\Concerns\FakesAuthServer;
use Tests\Concerns\MakesMp4Bytes;
use Tests\TestCase;

/**
 * The whole story through the API, as the two screens will drive it:
 * HQ uploads, builds, publishes and assigns; a store employee watches in
 * order, passes the quiz, and the course list shows them completed.
 */
class CourseEndToEndTest extends TestCase
{
    use BuildsCourseWorld, FakesAuthServer, MakesMp4Bytes, RefreshDatabase;

    public function test_build_assign_watch_pass_and_report(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $this->buildCourseWorld();
        $learner = $this->makeUser(1, 'Store crew');
        $this->grantStore($learner, $this->store->store_number, 'crew');

        // ── HQ ──────────────────────────────────────────────────────────
        $this->fakeAuthServer($this->trainer);

        $courseId = $this->postJson('/api/v1/courses', ['title' => 'Dough 101'], $this->headers())->assertCreated()->json('data.id');

        $uploadId = (string) Str::uuid();
        $bytes = $this->mp4Bytes(40_000);
        foreach (str_split($bytes, 20_000) as $i => $part) {
            $this->post("/api/v1/course-videos/uploads/{$uploadId}/chunks/{$i}", [
                'chunk' => UploadedFile::fake()->createWithContent("{$i}.part", $part),
            ], $this->headers())->assertOk();
        }
        $videoLessonId = $this->postJson("/api/v1/courses/{$courseId}/lessons", [
            'type' => 'video', 'title' => 'Stretching', 'upload_id' => $uploadId, 'file_name' => 'stretch.mp4',
            'total_size' => strlen($bytes), 'total_chunks' => 2, 'duration_seconds' => 60,
        ], $this->headers())->assertCreated()->json('data.id');

        $quizLesson = $this->postJson("/api/v1/courses/{$courseId}/lessons", [
            'type' => 'quiz', 'title' => 'Check', 'questions' => [
                ['type' => 'single', 'text' => 'Rest the dough?', 'options' => [
                    ['text' => 'Yes', 'is_correct' => true], ['text' => 'No', 'is_correct' => false],
                ]],
            ],
        ], $this->headers())->assertCreated()->json('data');

        $this->postJson("/api/v1/courses/{$courseId}", ['status' => 'published'], $this->headers())->assertOk();
        $this->postJson("/api/v1/courses/{$courseId}/assignments", [
            'audience' => 'stores', 'stores' => [$this->store->store_number],
            'due_date' => now('UTC')->addWeek()->toDateString(),
        ], $this->headers())->assertCreated()->assertJsonPath('data.new', 1);

        // ── The learner ─────────────────────────────────────────────────
        $this->authUser = User::query()->findOrFail($learner->id);

        $course = $this->getJson("/api/v1/my/courses/{$courseId}", $this->headers())->assertOk()->json('data');
        $this->assertSame(['open', 'locked'], array_column($course['lessons'], 'state'));
        $this->assertSame($bytes, $this->get($course['lessons'][0]['video']['stream_url'])->streamedContent());

        $progress = "/api/v1/my/courses/{$courseId}/lessons/{$videoLessonId}/progress";
        $this->postJson($progress, ['segments' => [], 'position' => 0], $this->headers())->assertOk();
        foreach ([[0, 30], [30, 55]] as [$from, $to]) {
            $this->travel($to - $from)->seconds();
            $last = $this->postJson($progress, ['segments' => [[$from, $to]], 'position' => $to], $this->headers())->assertOk();
        }
        $last->assertJsonPath('data.completed', true)->assertJsonPath('data.next_lesson_id', $quizLesson['id']);

        $questionId = $quizLesson['quiz']['questions'][0]['id'];
        $rightId = $quizLesson['quiz']['questions'][0]['options'][0]['id'];
        $this->postJson("/api/v1/my/courses/{$courseId}/lessons/{$quizLesson['id']}/quiz/attempts", [
            'attempt_no' => 1, 'answers' => [$questionId => [$rightId]],
        ], $this->headers())->assertCreated()->assertJsonPath('data.course.status', 'completed');

        $this->getJson('/api/v1/my/courses', $this->headers())
            ->assertJsonPath('data.to_do', [])
            ->assertJsonPath('data.completed.0.course.id', $courseId);

        // ── HQ sees it ──────────────────────────────────────────────────
        $this->authUser = $this->trainer;
        $this->getJson('/api/v1/courses', $this->headers())
            ->assertJsonPath('data.0.counts.completed', 1)
            ->assertJsonPath('data.0.counts.assigned', 1);

        $enrollment = CourseEnrollment::query()->sole();
        $this->assertSame(CourseEnrollmentStatus::Completed, $enrollment->status);
        $this->assertSame(100, $enrollment->progress_percent);
        $this->assertSame(100.0, $enrollment->quiz_score);
        $this->assertSame($this->store->store_number, $enrollment->store_code);
    }
}
