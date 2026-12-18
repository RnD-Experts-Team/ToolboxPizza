<?php

namespace Tests\Feature\Courses;

use App\Enums\CourseStatus;
use App\Enums\CourseVideoTranscodeStatus;
use App\Models\Course;
use App\Models\CourseLesson;
use App\Models\CourseVideo;
use App\Models\CourseVideoQuality;
use App\Services\Courses\Transcoding\CourseVideoTranscodeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsCourseWorld;
use Tests\Concerns\FakesAuthServer;
use Tests\Concerns\MakesMp4Bytes;
use Tests\TestCase;

/**
 * Lower qualities from the transcoding server (the old courses system's VPS):
 * the request, the callback, the download, the player's quality list, the
 * retry, the sweep and the cleanup. The server is faked with Http::fake,
 * answering the way the real one does.
 */
class CourseVideoTranscodeTest extends TestCase
{
    use BuildsCourseWorld, FakesAuthServer, MakesMp4Bytes, RefreshDatabase;

    private Course $course;

    /** What POST /api/transcode answers: 202, 409 (already completed) or 500. */
    private int $serverAnswer = 202;

    /** @var array<int, array<string, mixed>> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');

        $this->buildCourseWorld();
        $this->fakeAuthServer($this->trainer);

        config([
            'toolbox.courses.transcoding.enabled' => true,
            'toolbox.courses.transcoding.url' => 'http://transcoder.test',
            'toolbox.courses.transcoding.api_key' => 'secret-api-key',
            'toolbox.courses.transcoding.project_key' => 'toolbox_courses',
            'toolbox.courses.transcoding.qualities' => ['720p', '480p', '360p'],
            'toolbox.courses.transcoding.queue_connection' => 'sync',
        ]);

        Http::fake([
            'transcoder.test/api/transcode' => function (Request $request) {
                $this->sent[] = ['headers' => $request->headers(), 'data' => $request->data()];

                return match ($this->serverAnswer) {
                    409 => Http::response(['status' => 'completed', 'job_id' => 7], 409),
                    500 => Http::response('boom', 500),
                    default => Http::response(['status' => 'queued'], 202),
                };
            },
            'transcoder.test/api/download/*' => fn () => Http::response($this->mp4Bytes(3000)),
        ]);

        $this->course = $this->makeCourse(CourseStatus::Draft);
    }

    private function addVideoLessonViaApi(): CourseLesson
    {
        $uuid = $this->completedUpload($this->trainer->id);
        $id = $this->postJson("/api/v1/courses/{$this->course->id}/lessons", [
            'type' => 'video', 'title' => 'Stretching dough', 'upload_uuid' => $uuid,
        ], $this->headers())->assertCreated()->json('data.id');

        return CourseLesson::query()->findOrFail($id);
    }

    /** The callback URL the server was given, as a path. */
    private function callbackPath(int $request = 0): string
    {
        return (string) parse_url($this->sent[$request]['data']['callback_url'], PHP_URL_PATH);
    }

    /** @return array<string, mixed> */
    private function completedPayload(CourseVideo $video, array $qualities = ['720p', '480p', '360p']): array
    {
        $urls = [];
        foreach ($qualities as $q) {
            $urls[$q] = "http://transcoder.test/api/download/toolbox_courses/{$video->transcode_token}/{$q}";
        }

        return ['project_key' => 'toolbox_courses', 'video_id' => $video->transcode_token, 'status' => 'completed', 'download_urls' => $urls];
    }

    public function test_with_transcoding_off_a_new_video_has_no_qualities_and_nothing_is_sent(): void
    {
        config(['toolbox.courses.transcoding.enabled' => false]);

        $lesson = $this->addVideoLessonViaApi();

        $this->assertSame([], $this->sent);
        $this->assertSame(CourseVideoTranscodeStatus::None, $lesson->video->transcode_status);
        $this->getJson("/api/v1/courses/{$this->course->id}", $this->headers())
            ->assertJsonPath('data.lessons.0.video.transcode_status', 'none')
            ->assertJsonPath('data.lessons.0.video.qualities', []);
    }

    public function test_a_new_video_is_sent_to_the_server_the_way_the_old_system_did(): void
    {
        $lesson = $this->addVideoLessonViaApi();
        $video = $lesson->video;

        $this->assertCount(1, $this->sent);
        $sent = $this->sent[0];
        $this->assertSame(['secret-api-key'], $sent['headers']['X-API-Key']);
        $this->assertSame($video->transcode_token, $sent['data']['video_id']);
        $this->assertSame(['720p', '480p', '360p'], $sent['data']['qualities']);
        $this->assertMatchesRegularExpression('#^https?://[^/]+/api/transcode/course-videos/[A-Za-z0-9]{48}$#', $sent['data']['callback_url']);
        $this->assertSame(CourseVideoTranscodeStatus::Processing, $video->transcode_status);

        // The server can download the original through its signed link, with no token.
        $source = $this->get($sent['data']['video_url']);
        $source->assertOk();
        $this->assertSame(50_000, strlen($source->streamedContent()));

        // Only the hash of the secret is stored.
        $this->assertStringNotContainsString($video->transcode_secret_hash, $sent['data']['callback_url']);

        $this->getJson("/api/v1/courses/{$this->course->id}", $this->headers())
            ->assertJsonPath('data.lessons.0.video.transcode_status', 'processing')
            ->assertJsonPath('data.lessons.0.video.qualities', [])
            ->assertJsonMissingPath('data.lessons.0.video.transcode_secret_hash');
    }

    public function test_the_callback_downloads_every_quality_and_the_learner_can_play_each(): void
    {
        $lesson = $this->addVideoLessonViaApi();
        $video = $lesson->video;

        $this->postJson($this->callbackPath(), $this->completedPayload($video))
            ->assertOk()->assertJsonPath('message', 'Callback received.');

        $video->refresh();
        $this->assertSame(CourseVideoTranscodeStatus::Completed, $video->transcode_status);
        $this->assertNull($video->transcode_error);
        foreach (['720p', '480p', '360p'] as $q) {
            Storage::disk('local')->assertExists("course-videos/transcoded/{$video->id}/{$q}.mp4");
        }
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/api/download/') && $r->header('X-API-Key') === ['secret-api-key']);

        $this->getJson("/api/v1/courses/{$this->course->id}", $this->headers())
            ->assertJsonPath('data.lessons.0.video.transcode_status', 'completed')
            ->assertJsonPath('data.lessons.0.video.qualities', ['720p', '480p', '360p']);

        // The learner: the original stays `stream_url`; the qualities come best first.
        $this->course->update(['status' => CourseStatus::Published]);
        $learner = $this->makeUser(42, 'Carla');
        $this->enroll($learner, $this->course);
        $this->fakeAuthServer($learner);

        $player = $this->getJson("/api/v1/course-learning/{$this->course->id}", $this->headers())->assertOk()->json('data.lessons.0.video');
        $this->assertSame(['720p', '480p', '360p'], array_column($player['qualities'], 'quality'));

        $played = $this->get($player['qualities'][2]['stream_url']);
        $played->assertOk();
        $this->assertSame(3000, strlen($played->streamedContent()));
        $this->assertSame(50_000, strlen($this->get($player['stream_url'])->streamedContent()));

        // `q` is inside the signature: it cannot be changed.
        $this->get(str_replace('q=360p', 'q=720p', $player['qualities'][2]['stream_url']))->assertForbidden();
    }

    public function test_a_callback_needs_the_secret_the_project_key_and_the_video_id(): void
    {
        $video = $this->addVideoLessonViaApi()->video;
        $payload = $this->completedPayload($video);

        $this->postJson('/api/transcode/course-videos/'.str_repeat('a', 48), $payload)->assertNotFound();
        $this->postJson($this->callbackPath(), ['project_key' => 'courses_project'] + $payload)->assertForbidden();
        $this->postJson($this->callbackPath(), ['video_id' => 'someone-else'] + $payload)->assertForbidden();

        $this->assertSame(CourseVideoTranscodeStatus::Processing, $video->fresh()->transcode_status);
        $this->assertSame(0, CourseVideoQuality::query()->count());
    }

    public function test_download_links_off_the_transcoding_server_are_ignored(): void
    {
        $video = $this->addVideoLessonViaApi()->video;
        $payload = $this->completedPayload($video);
        $payload['download_urls'] = ['720p' => 'http://evil.test/x.mp4', '480p' => 'http://169.254.169.254/latest'];

        $this->postJson($this->callbackPath(), $payload)->assertOk();

        $video->refresh();
        $this->assertSame(CourseVideoTranscodeStatus::Failed, $video->transcode_status);
        $this->assertSame('The transcoding server sent no usable download links.', $video->transcode_error);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'evil.test') || str_contains($r->url(), '169.254'));
    }

    public function test_a_failed_callback_is_failed_and_the_retry_asks_again_with_a_new_secret(): void
    {
        $lesson = $this->addVideoLessonViaApi();
        $video = $lesson->video;
        $firstToken = $video->transcode_token;

        // Retry while the server is still working: refused.
        $this->postJson("/api/v1/courses/{$this->course->id}/lessons/{$lesson->id}/transcode", [], $this->headers())
            ->assertStatus(409)->assertJsonPath('error.code', 'TRANSCODE_RUNNING')->assertJsonPath('error.status', 'processing');

        $this->postJson($this->callbackPath(), ['project_key' => 'toolbox_courses', 'video_id' => $firstToken, 'status' => 'failed', 'error' => 'ffmpeg exited 1'])
            ->assertOk();
        $this->assertSame(CourseVideoTranscodeStatus::Failed, $video->fresh()->transcode_status);
        $this->assertStringContainsString('ffmpeg exited 1', $video->fresh()->transcode_error);

        $this->postJson("/api/v1/courses/{$this->course->id}/lessons/{$lesson->id}/transcode", [], $this->headers())
            ->assertStatus(202)->assertJsonPath('data.video.transcode_status', 'processing');

        $this->assertCount(2, $this->sent);
        // Same id for the server (it dedupes on it), a new callback URL.
        $this->assertSame($firstToken, $this->sent[1]['data']['video_id']);
        $this->assertNotSame($this->callbackPath(0), $this->callbackPath(1));

        // The old callback URL is worthless now; the new one works.
        $this->postJson($this->callbackPath(0), $this->completedPayload($video->fresh()))->assertNotFound();
        $this->postJson($this->callbackPath(1), $this->completedPayload($video->fresh(), ['480p']))->assertOk();
        $this->assertSame(CourseVideoTranscodeStatus::Completed, $video->fresh()->transcode_status);
    }

    public function test_a_video_the_server_already_finished_is_downloaded_at_once(): void
    {
        $this->serverAnswer = 409;

        $video = $this->addVideoLessonViaApi()->video->fresh();

        $this->assertSame(CourseVideoTranscodeStatus::Completed, $video->transcode_status);
        $this->assertSame(['720p', '480p', '360p'], $video->qualities->pluck('quality')->all());
        Http::assertSent(fn (Request $r) => $r->url() === "http://transcoder.test/api/download/toolbox_courses/{$video->transcode_token}/480p");
    }

    public function test_a_dead_server_fails_the_video_but_not_the_lesson(): void
    {
        $this->serverAnswer = 500;

        $lesson = $this->addVideoLessonViaApi();

        $this->assertSame(CourseVideoTranscodeStatus::Failed, $lesson->video->transcode_status);
        $this->assertStringContainsString('answered 500', $lesson->video->transcode_error);
    }

    public function test_retry_is_refused_when_transcoding_is_off_or_the_lesson_is_a_quiz(): void
    {
        $lesson = $this->addVideoLessonViaApi();
        $quiz = $this->addQuizLesson($this->course);

        $this->postJson("/api/v1/courses/{$this->course->id}/lessons/{$quiz->id}/transcode", [], $this->headers())
            ->assertUnprocessable()->assertJsonPath('error.code', 'TRANSCODE_NO_VIDEO');

        config(['toolbox.courses.transcoding.enabled' => false]);
        $this->postJson("/api/v1/courses/{$this->course->id}/lessons/{$lesson->id}/transcode", [], $this->headers())
            ->assertStatus(409)->assertJsonPath('error.code', 'TRANSCODING_DISABLED');

        $this->postJson("/api/v1/courses/{$this->course->id}/lessons/999/transcode", [], $this->headers())->assertNotFound();
    }

    public function test_the_sweep_fails_requests_that_never_got_an_answer(): void
    {
        $video = $this->addVideoLessonViaApi()->video;

        $this->artisan('courses:transcode-sweep')->assertSuccessful();
        $this->assertSame(CourseVideoTranscodeStatus::Processing, $video->fresh()->transcode_status);

        $this->travel(7)->hours();
        $this->artisan('courses:transcode-sweep')->expectsOutput('Marked 1 stuck video(s) as failed.')->assertSuccessful();
        $this->assertSame(CourseVideoTranscodeStatus::Failed, $video->fresh()->transcode_status);

        // A stuck request may be retried.
        $lesson = CourseLesson::query()->where('video_id', $video->id)->first();
        $this->postJson("/api/v1/courses/{$this->course->id}/lessons/{$lesson->id}/transcode", [], $this->headers())->assertStatus(202);
    }

    public function test_the_upload_prune_keeps_qualities_and_removes_them_with_an_unused_video(): void
    {
        $lesson = $this->addVideoLessonViaApi();
        $video = $lesson->video;
        $this->postJson($this->callbackPath(), $this->completedPayload($video))->assertOk();

        $this->travel(48)->hours();
        $this->artisan('courses:prune-uploads')->assertSuccessful();
        Storage::disk('local')->assertExists("course-videos/transcoded/{$video->id}/480p.mp4");

        // A video no lesson uses goes, with its qualities.
        CourseLesson::query()->whereKey($lesson->id)->update(['video_id' => null]);
        $this->artisan('courses:prune-uploads')->assertSuccessful();
        Storage::disk('local')->assertMissing("course-videos/transcoded/{$video->id}/480p.mp4");
        $this->assertSame(0, CourseVideoQuality::query()->count());
    }

    public function test_the_service_is_a_no_op_when_off(): void
    {
        config(['toolbox.courses.transcoding.enabled' => false]);
        $video = CourseVideo::query()->create([
            'path' => 'x.mp4', 'file_name' => 'x.mp4', 'mime_type' => 'video/mp4', 'size_bytes' => 1, 'duration_seconds' => 1,
        ]);

        app(CourseVideoTranscodeService::class)->queue($video);

        $this->assertSame(CourseVideoTranscodeStatus::None, $video->fresh()->transcode_status);
        $this->assertSame([], $this->sent);
    }
}
