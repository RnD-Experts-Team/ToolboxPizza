<?php

namespace Tests\Feature\Courses;

use App\Enums\CourseEnrollmentStatus;
use App\Enums\CourseStatus;
use App\Models\Course;
use App\Models\CourseLesson;
use App\Models\CourseVideo;
use App\Models\QuizAttempt;
use App\Services\Courses\CourseVideoUploadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Concerns\BuildsCourseWorld;
use Tests\Concerns\FakesAuthServer;
use Tests\Concerns\MakesMp4Bytes;
use Tests\TestCase;

/**
 * Adding, changing, reordering and removing lessons - including the video
 * lesson that assembles an upload, and the locks that protect what people
 * have already started.
 */
class CourseLessonTest extends TestCase
{
    use BuildsCourseWorld, FakesAuthServer, MakesMp4Bytes, RefreshDatabase;

    private Course $course;

    private CourseVideoUploadService $uploads;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->buildCourseWorld();
        $this->fakeAuthServer($this->trainer);

        $this->course = $this->makeCourse(CourseStatus::Draft);
        $this->uploads = app(CourseVideoUploadService::class);
    }

    /**
     * A complete upload (start + every chunk, as the browser does) and the
     * field that names it in the lesson request.
     *
     * @return array{upload_uuid: string}
     */
    private function uploadVideo(int $size = 50_000, int $chunks = 3): array
    {
        return ['upload_uuid' => $this->completedUpload($this->trainer->id, $size, $chunks)];
    }

    /**
     * @return array<int, string>
     */
    private function assembledFiles(): array
    {
        return array_values(array_filter(
            Storage::disk('local')->allFiles('course-videos'),
            fn ($p) => ! str_starts_with($p, CourseVideoUploadService::CHUNK_ROOT.'/'),
        ));
    }

    private function addLesson(array $data): TestResponse
    {
        return $this->postJson("/api/v1/courses/{$this->course->id}/lessons", $data, $this->headers());
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function questions(): array
    {
        return [
            ['type' => 'single', 'text' => 'Safe holding temperature?', 'points' => 2, 'options' => [
                ['text' => '63°C or above', 'is_correct' => true],
                ['text' => 'Room temperature', 'is_correct' => false],
            ]],
            ['type' => 'multiple', 'text' => 'Wash hands when?', 'options' => [
                ['text' => 'After the bathroom', 'is_correct' => true],
                ['text' => 'After raw meat', 'is_correct' => true],
                ['text' => 'Never', 'is_correct' => false],
            ]],
        ];
    }

    // ── Video lessons ──────────────────────────────────────────────────────

    public function test_a_video_lesson_takes_a_complete_upload(): void
    {
        $upload = $this->uploadVideo();

        $response = $this->addLesson(['type' => 'video', 'title' => 'Stretching dough'] + $upload);

        // File name, duration and size in pixels come from the upload's start.
        $response->assertCreated()
            ->assertJsonPath('data.type', 'video')
            ->assertJsonPath('data.position', 1)
            ->assertJsonPath('data.is_required', true)
            ->assertJsonPath('data.video.file_name', 'how-to-stretch-dough.mp4')
            ->assertJsonPath('data.video.size_bytes', 50_000)
            ->assertJsonPath('data.video.duration_seconds', 312)
            ->assertJsonPath('data.video.width', 1920);

        $video = CourseVideo::query()->findOrFail($response->json('data.video.id'));
        $this->assertSame('video/mp4', $video->mime_type);
        Storage::disk('local')->assertExists($video->path);

        // The upload record is gone once the lesson has the file...
        Storage::disk('local')->assertMissing($this->uploads->chunkDirectory($this->trainer->id, $upload['upload_uuid']));

        // ...so it cannot be used a second time.
        $this->addLesson(['type' => 'video', 'title' => 'Again'] + $upload)
            ->assertNotFound()->assertJsonPath('error.code', 'VIDEO_UPLOAD_NOT_FOUND');
    }

    public function test_an_upload_still_missing_chunks_is_refused_and_nothing_is_created(): void
    {
        $uuid = $this->uploads->start($this->trainer->id, 3, 30_000, 'v.mp4', 60, null, null)['upload_uuid'];
        $parts = str_split($this->mp4Bytes(30_000), 10_000);
        $this->uploads->storeChunk($this->trainer->id, $uuid, 0, UploadedFile::fake()->createWithContent('0.part', $parts[0]));
        $this->uploads->storeChunk($this->trainer->id, $uuid, 2, UploadedFile::fake()->createWithContent('2.part', $parts[2]));

        $this->addLesson(['type' => 'video', 'title' => 'V', 'upload_uuid' => $uuid])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VIDEO_UPLOAD_INCOMPLETE')
            ->assertJsonPath('error.missing', [1]);

        $this->assertSame(0, CourseLesson::query()->count());
    }

    public function test_an_unknown_or_someone_elses_upload_is_not_found(): void
    {
        $this->addLesson(['type' => 'video', 'title' => 'V', 'upload_uuid' => (string) Str::uuid()])
            ->assertNotFound()->assertJsonPath('error.code', 'VIDEO_UPLOAD_NOT_FOUND');

        $theirs = $this->completedUpload($this->makeUser(77, 'Other admin')->id);
        $this->addLesson(['type' => 'video', 'title' => 'V', 'upload_uuid' => $theirs])
            ->assertNotFound()->assertJsonPath('error.code', 'VIDEO_UPLOAD_NOT_FOUND');

        $this->assertSame(0, CourseLesson::query()->count());
    }

    public function test_a_failed_lesson_insert_keeps_the_upload_for_a_retry(): void
    {
        $upload = $this->uploadVideo();
        CourseVideo::creating(function () {
            throw new RuntimeException('database went away');
        });

        $this->addLesson(['type' => 'video', 'title' => 'V'] + $upload)->assertServerError();
        $this->assertSame(0, CourseLesson::query()->count());

        // Still complete, file and all: the retry needs no new upload.
        $this->assertCount(1, $this->assembledFiles());
        CourseVideo::flushEventListeners();

        $this->addLesson(['type' => 'video', 'title' => 'V'] + $upload)->assertCreated();
        $this->assertSame(1, CourseLesson::query()->count());
    }

    public function test_a_double_clicked_add_is_refused_while_the_first_is_running(): void
    {
        $upload = $this->uploadVideo();
        $lock = Cache::lock("course-upload:{$this->trainer->id}:{$upload['upload_uuid']}", 60);
        $lock->get();

        $this->addLesson(['type' => 'video', 'title' => 'V'] + $upload)
            ->assertStatus(409)->assertJsonPath('error.code', 'VIDEO_UPLOAD_BUSY');

        $lock->release();
        $this->addLesson(['type' => 'video', 'title' => 'V'] + $upload)->assertCreated();
    }

    public function test_a_video_lesson_needs_its_upload_and_takes_no_quiz_fields(): void
    {
        $this->addLesson(['type' => 'video', 'title' => 'V'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('upload_uuid');

        $this->addLesson(['type' => 'video', 'title' => 'V', 'upload_uuid' => 'not-a-uuid'])
            ->assertUnprocessable()->assertJsonValidationErrors('upload_uuid');

        $this->addLesson(['type' => 'video', 'title' => 'V', 'questions' => $this->questions(), 'pass_percent' => 50] + $this->uploadVideo())
            ->assertUnprocessable()->assertJsonValidationErrors(['questions', 'pass_percent']);
    }

    public function test_a_video_can_be_replaced_until_someone_starts_watching(): void
    {
        $lesson = $this->addVideoLesson($this->course);
        $oldVideoId = $lesson->video_id;

        $this->postJson("/api/v1/courses/{$this->course->id}/lessons/{$lesson->id}", $this->uploadVideo(), $this->headers())
            ->assertOk();
        $this->assertNotSame($oldVideoId, $lesson->fresh()->video_id);

        $enrollment = $this->enroll($this->makeUser(1), $this->course, CourseEnrollmentStatus::InProgress);
        $this->progressFor($enrollment, $lesson->fresh(), ['watched_seconds' => 10]);

        $upload = $this->uploadVideo();
        $this->postJson("/api/v1/courses/{$this->course->id}/lessons/{$lesson->id}", $upload, $this->headers())
            ->assertStatus(409)->assertJsonPath('error.code', 'LESSON_HAS_PROGRESS');

        // Refused before touching the upload: it is still complete for another use.
        $this->uploads->completed($this->trainer->id, $upload['upload_uuid']);
    }

    // ── Quiz lessons ───────────────────────────────────────────────────────

    public function test_a_quiz_lesson_is_created_with_its_questions_and_default_settings(): void
    {
        $response = $this->addLesson(['type' => 'quiz', 'title' => 'Food safety quiz', 'questions' => $this->questions()]);

        $response->assertCreated()
            ->assertJsonPath('data.type', 'quiz')
            ->assertJsonPath('data.quiz.pass_percent', 80)
            ->assertJsonPath('data.quiz.max_attempts', 3)
            ->assertJsonPath('data.quiz.total_points', 3)
            ->assertJsonPath('data.quiz.questions.0.points', 2)
            ->assertJsonPath('data.quiz.questions.1.points', 1)
            ->assertJsonPath('data.quiz.questions.1.options.1.is_correct', true)
            ->assertJsonPath('data.quiz.questions.1.options.2.position', 3);
    }

    public function test_a_single_choice_needs_exactly_one_right_answer(): void
    {
        $questions = $this->questions();
        $questions[0]['options'][1]['is_correct'] = true;

        $this->addLesson(['type' => 'quiz', 'title' => 'Q', 'questions' => $questions])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'QUIZ_INVALID')
            ->assertJsonPath('error.reason', 'single_needs_one_correct')
            ->assertJsonPath('error.question_index', 0);
    }

    public function test_a_multiple_choice_needs_at_least_one_right_answer(): void
    {
        $questions = $this->questions();
        foreach ($questions[1]['options'] as $i => $o) {
            $questions[1]['options'][$i]['is_correct'] = false;
        }

        $this->addLesson(['type' => 'quiz', 'title' => 'Q', 'questions' => $questions])
            ->assertJsonPath('error.reason', 'multiple_needs_a_correct')
            ->assertJsonPath('error.question_index', 1);
    }

    public function test_quiz_shape_is_validated(): void
    {
        $this->addLesson(['type' => 'quiz', 'title' => 'Q'])
            ->assertUnprocessable()->assertJsonValidationErrors('questions');

        $this->addLesson(['type' => 'quiz', 'title' => 'Q', 'questions' => [
            ['type' => 'single', 'text' => '?', 'options' => [['text' => 'only one', 'is_correct' => true]]],
        ]])->assertUnprocessable()->assertJsonValidationErrors('questions.0.options');

        $this->addLesson(['type' => 'quiz', 'title' => 'Q', 'pass_percent' => 0, 'max_attempts' => 11, 'questions' => $this->questions()])
            ->assertUnprocessable()->assertJsonValidationErrors(['pass_percent', 'max_attempts']);

        $this->addLesson(['type' => 'quiz', 'title' => 'Q', 'upload_uuid' => (string) Str::uuid(), 'questions' => $this->questions()])
            ->assertUnprocessable()->assertJsonValidationErrors('upload_uuid');
    }

    public function test_questions_are_replaced_whole_until_the_first_attempt(): void
    {
        $lessonId = $this->addLesson(['type' => 'quiz', 'title' => 'Q', 'questions' => $this->questions()])->json('data.id');

        $this->postJson("/api/v1/courses/{$this->course->id}/lessons/{$lessonId}", [
            'questions' => [['type' => 'single', 'text' => 'Only question now', 'options' => [
                ['text' => 'Yes', 'is_correct' => true], ['text' => 'No', 'is_correct' => false],
            ]]],
            'pass_percent' => 60,
        ], $this->headers())->assertOk()
            ->assertJsonCount(1, 'data.quiz.questions')
            ->assertJsonPath('data.quiz.questions.0.text', 'Only question now')
            ->assertJsonPath('data.quiz.pass_percent', 60);

        $lesson = CourseLesson::query()->findOrFail($lessonId);
        $enrollment = $this->enroll($this->makeUser(1), $this->course, CourseEnrollmentStatus::InProgress);
        $progress = $this->progressFor($enrollment, $lesson);
        QuizAttempt::query()->create([
            'lesson_progress_id' => $progress->id, 'enrollment_id' => $enrollment->id, 'lesson_id' => $lessonId,
            'user_id' => $enrollment->user_id, 'attempt_no' => 1,
            'score' => 0, 'passed' => false, 'submitted_at' => now(),
        ]);

        $this->postJson("/api/v1/courses/{$this->course->id}/lessons/{$lessonId}", ['questions' => $this->questions()], $this->headers())
            ->assertStatus(409)->assertJsonPath('error.code', 'QUIZ_LOCKED');

        // Settings and the title can still change.
        $this->postJson("/api/v1/courses/{$this->course->id}/lessons/{$lessonId}", ['title' => 'Renamed', 'max_attempts' => 5], $this->headers())
            ->assertOk()->assertJsonPath('data.title', 'Renamed')->assertJsonPath('data.quiz.max_attempts', 5);
    }

    public function test_fields_of_the_other_lesson_type_are_refused_on_update(): void
    {
        $video = $this->addVideoLesson($this->course);
        $quiz = $this->addQuizLesson($this->course);

        $this->postJson("/api/v1/courses/{$this->course->id}/lessons/{$video->id}", ['pass_percent' => 50], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('pass_percent');
        $this->postJson("/api/v1/courses/{$this->course->id}/lessons/{$quiz->id}", $this->uploadVideo(), $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('upload_uuid');
    }

    // ── Order and removal ──────────────────────────────────────────────────

    public function test_lessons_are_reordered_with_the_full_list(): void
    {
        $a = $this->addVideoLesson($this->course);
        $b = $this->addQuizLesson($this->course);
        $c = $this->addVideoLesson($this->course);

        $this->postJson("/api/v1/courses/{$this->course->id}", ['lesson_order' => [$c->id, $a->id, $b->id]], $this->headers())
            ->assertOk();

        $this->assertSame([$c->id, $a->id, $b->id], $this->course->lessons()->pluck('id')->all());
        $this->assertSame([1, 2, 3], $this->course->lessons()->pluck('position')->all());
    }

    public function test_an_incomplete_or_foreign_or_repeated_order_is_refused(): void
    {
        $a = $this->addVideoLesson($this->course);
        $b = $this->addVideoLesson($this->course);
        $foreign = $this->addVideoLesson($this->makeCourse(CourseStatus::Draft));

        $this->postJson("/api/v1/courses/{$this->course->id}", ['lesson_order' => [$b->id]], $this->headers())
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'LESSON_ORDER_MISMATCH')
            ->assertJsonPath('error.missing', [$a->id])
            ->assertJsonPath('error.unknown', []);

        $this->postJson("/api/v1/courses/{$this->course->id}", ['lesson_order' => [$a->id, $b->id, $foreign->id]], $this->headers())
            ->assertJsonPath('error.unknown', [$foreign->id]);

        $this->postJson("/api/v1/courses/{$this->course->id}", ['lesson_order' => [$a->id, $b->id, $b->id]], $this->headers())
            ->assertJsonPath('error.unknown', [$b->id]);

        $this->assertSame([$a->id, $b->id], $this->course->lessons()->pluck('id')->all(), 'unchanged');
    }

    public function test_removing_a_lesson_closes_the_gap_and_keeps_its_history(): void
    {
        $a = $this->addVideoLesson($this->course);
        $b = $this->addVideoLesson($this->course);
        $c = $this->addVideoLesson($this->course);
        $enrollment = $this->enroll($this->makeUser(1), $this->course, CourseEnrollmentStatus::InProgress);
        $progress = $this->progressFor($enrollment, $b, ['watched_seconds' => 30]);

        $this->deleteJson("/api/v1/courses/{$this->course->id}/lessons/{$b->id}", [], $this->headers())->assertNoContent();

        $this->assertSame([$a->id, $c->id], $this->course->lessons()->pluck('id')->all());
        $this->assertSame([1, 2], $this->course->lessons()->pluck('position')->all());
        $this->assertSame($b->id, $progress->fresh()->lesson->id, 'progress still points at the removed lesson');

        // A new lesson goes after the live ones.
        $new = $this->addVideoLesson($this->course);
        $this->assertSame(3, $new->position);
    }

    public function test_a_lesson_of_another_course_or_a_removed_one_is_404(): void
    {
        $other = $this->makeCourse(CourseStatus::Draft);
        $foreign = $this->addVideoLesson($other);
        $removed = $this->addVideoLesson($this->course);
        $removed->delete();

        $this->postJson("/api/v1/courses/{$this->course->id}/lessons/{$foreign->id}", ['title' => 'x'], $this->headers())->assertNotFound();
        $this->deleteJson("/api/v1/courses/{$this->course->id}/lessons/{$removed->id}", [], $this->headers())->assertNotFound();
        $this->postJson('/api/v1/courses/999/lessons', ['type' => 'quiz', 'title' => 'x', 'questions' => $this->questions()], $this->headers())->assertNotFound();
    }
}
