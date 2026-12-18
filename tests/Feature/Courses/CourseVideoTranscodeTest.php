<?php

namespace Tests\Feature\Courses;

use App\Enums\CourseStatus;
use App\Enums\CourseVideoTranscodeStatus;
use App\Jobs\DownloadCourseVideoQualitiesJob;
use App\Jobs\RequestCourseVideoTranscodeJob;
use App\Models\Course;
use App\Models\CourseLesson;
use App\Models\CourseVideo;
use App\Models\CourseVideoQuality;
use App\Services\Courses\Transcoding\CourseVideoTranscodeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Jobs\DatabaseJob;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsCourseWorld;
use Tests\Concerns\FakesAuthServer;
use Tests\Concerns\MakesMp4Bytes;
use Tests\TestCase;

/**
 * Lower qualities from the transcoding server: the request, the callback, the
 * download, the three levels a player gets, the retry, the sweep and the
 * cleanup. The server is faked with Http::fake, answering the way the real
 * one does (202 for a new video id, 409 for any it has seen before).
 */
class CourseVideoTranscodeTest extends TestCase
{
    use BuildsCourseWorld, FakesAuthServer, MakesMp4Bytes, RefreshDatabase;

    private Course $course;

    /** What POST /api/transcode answers. */
    private int $serverAnswer = 202;

    /** @var array<int, array<string, mixed>> */
    private array $sent = [];

    /** @var array<int, string> qualities the server cannot find */
    private array $missing = [];

    /** Runs while a quality is being downloaded (a retry or the sweep happening meanwhile). */
    private ?\Closure $whileDownloading = null;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');

        $this->buildCourseWorld();
        $this->fakeAuthServer($this->trainer);

        config([
            'toolbox.courses.transcoding.url' => 'http://transcoder.test',
            'toolbox.courses.transcoding.api_key' => 'secret-api-key',
            'toolbox.courses.transcoding.project_key' => 'toolbox_courses',
            // The `long` connection is a database queue; here its jobs run at once.
            'queue.connections.long' => ['driver' => 'sync'],
        ]);

        Http::fake([
            'transcoder.test/api/transcode' => function (Request $request) {
                $this->sent[] = ['headers' => $request->headers(), 'data' => $request->data()];

                return match ($this->serverAnswer) {
                    409 => Http::response(['error' => 'Job already exists', 'status' => 'completed'], 409),
                    422 => Http::response(['message' => 'invalid'], 422),
                    500 => Http::response('boom', 500),
                    default => Http::response(['status' => 'queued'], 202),
                };
            },
            'transcoder.test/api/download/*' => function (Request $request) {
                if ($this->whileDownloading) {
                    ($this->whileDownloading)();
                }

                return in_array(basename($request->url()), $this->missing, true)
                    ? Http::response('nope', 404)
                    : Http::response($this->mp4Bytes(3000));
            },
        ]);

        $this->course = $this->makeCourse(CourseStatus::Draft);
    }

    private function addVideoLessonViaApi(?int $height = 1080): CourseLesson
    {
        $uuid = $this->completedUpload($this->trainer->id, height: $height);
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
    private function completedPayload(CourseVideo $video, array $downloadUrls = []): array
    {
        return [
            'project_key' => 'toolbox_courses',
            'video_id' => $video->transcode_token,
            'status' => 'completed',
            'download_urls' => $downloadUrls,
        ];
    }

    private function retryUrl(CourseLesson $lesson): string
    {
        return "/api/v1/courses/{$this->course->id}/lessons/{$lesson->id}/transcode";
    }

    /** Publishes the course and returns what a learner assigned to it gets for the first lesson's video. */
    private function learnerVideo(): array
    {
        $this->course->update(['status' => CourseStatus::Published]);
        $learner = $this->makeUser(42, 'Carla');
        $this->enroll($learner, $this->course);
        $this->fakeAuthServer($learner);

        return $this->getJson("/api/v1/course-learning/{$this->course->id}", $this->headers())->assertOk()->json('data.lessons.0.video');
    }

    public function test_without_a_server_address_and_key_a_new_video_has_only_the_original_and_nothing_is_sent(): void
    {
        config(['toolbox.courses.transcoding.api_key' => '']);

        $lesson = $this->addVideoLessonViaApi();

        $this->assertSame([], $this->sent);
        $this->assertSame(CourseVideoTranscodeStatus::None, $lesson->video->transcode_status);
        $this->getJson("/api/v1/courses/{$this->course->id}", $this->headers())
            ->assertJsonPath('data.lessons.0.video.transcode_status', 'none')
            ->assertJsonCount(1, 'data.lessons.0.video.qualities')
            ->assertJsonPath('data.lessons.0.video.qualities.0.key', 'high')
            ->assertJsonPath('data.lessons.0.video.qualities.0.label', 'Original');
    }

    public function test_a_new_video_is_sent_with_a_fresh_id_a_day_long_source_link_and_the_qualities_below_it(): void
    {
        $video = $this->addVideoLessonViaApi()->video;

        $this->assertCount(1, $this->sent);
        $sent = $this->sent[0];
        $this->assertSame(['secret-api-key'], $sent['headers']['X-API-Key']);
        $this->assertTrue(Str::isUuid($video->transcode_token));
        $this->assertSame($video->transcode_token, $sent['data']['video_id']);
        $this->assertSame(['360p', '480p', '720p'], $sent['data']['qualities']);
        $this->assertMatchesRegularExpression('#^https?://[^/]+/api/transcode/course-videos/[A-Za-z0-9]{48}$#', $sent['data']['callback_url']);
        $this->assertSame(CourseVideoTranscodeStatus::Processing, $video->transcode_status);

        // The server can download the original through its signed link, with no token...
        $source = $this->get($sent['data']['video_url']);
        $source->assertOk();
        $this->assertSame(50_000, strlen($source->streamedContent()));

        // ...and the link lives a day: the server's single worker may queue the video for hours.
        parse_str((string) parse_url($sent['data']['video_url'], PHP_URL_QUERY), $query);
        $this->assertEqualsWithDelta(now()->addHours(24)->timestamp, (int) $query['expires'], 120);

        // Only the hash of the secret is stored.
        $this->assertStringNotContainsString($video->transcode_secret_hash, $sent['data']['callback_url']);

        $this->getJson("/api/v1/courses/{$this->course->id}", $this->headers())
            ->assertJsonPath('data.lessons.0.video.transcode_status', 'processing')
            ->assertJsonMissingPath('data.lessons.0.video.transcode_secret_hash');
    }

    public function test_the_callback_downloads_every_quality_and_the_learner_gets_three_levels(): void
    {
        $video = $this->addVideoLessonViaApi()->video;

        $this->postJson($this->callbackPath(), $this->completedPayload($video))
            ->assertOk()->assertJsonPath('message', 'Callback received.');

        $video->refresh();
        $this->assertSame(CourseVideoTranscodeStatus::Completed, $video->transcode_status);
        $this->assertNull($video->transcode_error);
        foreach (['360p', '480p', '720p'] as $q) {
            Storage::disk('local')->assertExists("course-videos/transcoded/{$video->id}/{$video->transcode_token}/{$q}.mp4");
        }
        Http::assertSent(fn (Request $r) => $r->url() === "http://transcoder.test/api/download/toolbox_courses/{$video->transcode_token}/480p"
            && $r->header('X-API-Key') === ['secret-api-key']);

        $this->getJson("/api/v1/courses/{$this->course->id}", $this->headers())
            ->assertJsonPath('data.lessons.0.video.transcode_status', 'completed')
            ->assertJsonPath('data.lessons.0.video.transcode_error', null)
            ->assertJsonPath('data.lessons.0.video.qualities.0.key', 'low')
            ->assertJsonPath('data.lessons.0.video.qualities.2.label', '720p');

        $player = $this->learnerVideo();
        $this->assertSame(['low', 'medium', 'high'], array_column($player['qualities'], 'key'));
        $this->assertSame(['360p', '480p', '720p'], array_column($player['qualities'], 'label'));
        foreach ($player['qualities'] as $level) {
            $this->assertSame(3000, strlen($this->get($level['stream_url'])->streamedContent()));
        }
        // `stream_url` is the high level; for a 1080p source that is the 720p file.
        $this->assertSame($player['qualities'][2]['stream_url'], $player['stream_url']);

        // `q` is inside the signature: it cannot be changed.
        $this->get(str_replace('q=360p', 'q=720p', $player['qualities'][0]['stream_url']))->assertForbidden();
    }

    public function test_a_source_of_720p_or_less_keeps_the_original_as_its_high_level(): void
    {
        $video = $this->addVideoLessonViaApi(720)->video;
        $this->assertSame(['360p', '480p'], $this->sent[0]['data']['qualities']);

        $this->postJson($this->callbackPath(), $this->completedPayload($video))->assertOk();

        $player = $this->learnerVideo();
        $this->assertSame(['360p', '480p', 'Original'], array_column($player['qualities'], 'label'));
        $this->assertSame(['low', 'medium', 'high'], array_column($player['qualities'], 'key'));
        $this->assertSame(50_000, strlen($this->get($player['qualities'][2]['stream_url'])->streamedContent()));
        $this->assertSame($player['qualities'][2]['stream_url'], $player['stream_url']);
    }

    public function test_only_qualities_below_the_source_are_requested_and_never_upscaled(): void
    {
        $this->addVideoLessonViaApi(480);
        $this->assertSame(['360p'], $this->sent[0]['data']['qualities']);

        $this->addVideoLessonViaApi(361);
        $this->assertSame(['360p'], $this->sent[1]['data']['qualities']);

        $service = app(CourseVideoTranscodeService::class);
        $this->assertSame([], $service->qualitiesFor(360));
        $this->assertSame(['360p', '480p'], $service->qualitiesFor(720));
        $this->assertSame(['360p', '480p', '720p'], $service->qualitiesFor(721));
        // Unknown height: the two lower ones, never the top.
        $this->assertSame(['360p', '480p'], $service->qualitiesFor(null));
    }

    public function test_a_source_no_taller_than_360p_is_not_sent_and_plays_the_original_at_every_level(): void
    {
        $video = $this->addVideoLessonViaApi(300)->video;

        $this->assertSame([], $this->sent);
        $this->assertSame(CourseVideoTranscodeStatus::None, $video->fresh()->transcode_status);
        $this->assertNull($video->fresh()->transcode_token);

        $player = $this->learnerVideo();
        $this->assertCount(1, $player['qualities']);
        $this->assertSame('high', $player['qualities'][0]['key']);
        $this->assertSame(50_000, strlen($this->get($player['stream_url'])->streamedContent()));
    }

    public function test_the_two_jobs_run_on_the_long_connection(): void
    {
        Queue::fake();

        $this->addVideoLessonViaApi();
        Queue::assertPushed(RequestCourseVideoTranscodeJob::class, fn (RequestCourseVideoTranscodeJob $job) => $job->connection === 'long');

        $this->assertSame(120, (new RequestCourseVideoTranscodeJob(1, 'x'))->timeout);
        $this->assertLessThan(4000, (new DownloadCourseVideoQualitiesJob(1, 'x', []))->timeout);
        $this->assertSame('long', (new DownloadCourseVideoQualitiesJob(1, 'x', []))->connection);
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

    public function test_download_links_in_the_callback_are_ignored_the_files_come_from_the_configured_server(): void
    {
        $video = $this->addVideoLessonViaApi()->video;
        $links = ['720p' => 'http://evil.test/x.mp4', '480p' => 'http://169.254.169.254/latest', '1080p' => 'http://evil.test/y.mp4'];

        $this->postJson($this->callbackPath(), $this->completedPayload($video, $links))->assertOk();

        $this->assertSame(CourseVideoTranscodeStatus::Completed, $video->fresh()->transcode_status);
        $this->assertSame(['360p', '480p', '720p'], $video->qualities()->pluck('quality')->sort()->values()->all());
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'evil.test') || str_contains($r->url(), '169.254'));
    }

    public function test_a_repeated_completed_callback_starts_one_download(): void
    {
        $video = $this->addVideoLessonViaApi()->video;
        Queue::fake();

        $this->postJson($this->callbackPath(), $this->completedPayload($video))->assertOk();
        $this->postJson($this->callbackPath(), $this->completedPayload($video))->assertOk();
        $this->postJson($this->callbackPath(), ['status' => 'failed', 'error' => 'late'] + $this->completedPayload($video))->assertOk();

        Queue::assertPushed(DownloadCourseVideoQualitiesJob::class, 1);
        Queue::assertPushed(DownloadCourseVideoQualitiesJob::class, fn (DownloadCourseVideoQualitiesJob $job) => $job->connection === 'long'
            && $job->videoId === $video->id
            && $job->token === $video->transcode_token
            && $job->qualities === ['360p', '480p', '720p']);
        // The late "failed" did not undo the swap to downloading.
        $this->assertSame(CourseVideoTranscodeStatus::Downloading, $video->fresh()->transcode_status);
    }

    public function test_a_retry_while_the_download_runs_wins_and_the_download_is_thrown_away(): void
    {
        $lesson = $this->addVideoLessonViaApi();
        $video = $lesson->video;
        $oldToken = $video->transcode_token;

        // Mid-download the video is taken over by a new request (what a retry does).
        $this->whileDownloading = function () use ($video) {
            CourseVideo::query()->whereKey($video->id)->update([
                'transcode_status' => CourseVideoTranscodeStatus::Pending->value,
                'transcode_token' => (string) Str::uuid(),
            ]);
            $this->whileDownloading = null;
        };

        $this->postJson($this->callbackPath(), $this->completedPayload($video))->assertOk();

        $video->refresh();
        $this->assertSame(CourseVideoTranscodeStatus::Pending, $video->transcode_status);
        $this->assertNotSame($oldToken, $video->transcode_token);
        $this->assertSame(0, CourseVideoQuality::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles("course-videos/transcoded/{$video->id}"));
    }

    public function test_the_sweep_during_the_download_wins_and_the_download_is_thrown_away(): void
    {
        $video = $this->addVideoLessonViaApi()->video;

        $this->whileDownloading = function () {
            $this->travel(25)->hours();
            $this->artisan('courses:transcode-sweep')->assertSuccessful();
            $this->whileDownloading = null;
        };

        $this->postJson($this->callbackPath(), $this->completedPayload($video))->assertOk();

        $video->refresh();
        $this->assertSame(CourseVideoTranscodeStatus::Failed, $video->transcode_status);
        $this->assertSame(0, CourseVideoQuality::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles("course-videos/transcoded/{$video->id}"));
    }

    public function test_one_good_quality_still_completes_and_the_miss_is_noted(): void
    {
        $video = $this->addVideoLessonViaApi()->video;
        $this->missing = ['480p'];

        $this->postJson($this->callbackPath(), $this->completedPayload($video))->assertOk();

        $video->refresh();
        $this->assertSame(CourseVideoTranscodeStatus::Completed, $video->transcode_status);
        $this->assertStringContainsString('480p', $video->transcode_error);
        $this->assertSame(['360p', '720p'], $video->qualities()->pluck('quality')->sort()->values()->all());
    }

    public function test_a_failed_callback_is_failed_and_the_retry_is_a_new_request_with_a_new_id_and_secret(): void
    {
        $lesson = $this->addVideoLessonViaApi();
        $video = $lesson->video;
        $firstToken = $video->transcode_token;

        // Retry while the server is still working: refused.
        $this->postJson($this->retryUrl($lesson), [], $this->headers())
            ->assertStatus(409)->assertJsonPath('error.code', 'TRANSCODE_RUNNING')->assertJsonPath('error.status', 'processing');

        $this->postJson($this->callbackPath(), ['project_key' => 'toolbox_courses', 'video_id' => $firstToken, 'status' => 'failed', 'error' => 'ffmpeg exited 1'])
            ->assertOk();
        $this->assertSame(CourseVideoTranscodeStatus::Failed, $video->fresh()->transcode_status);
        $this->assertStringContainsString('ffmpeg exited 1', $video->fresh()->transcode_error);

        $this->postJson($this->retryUrl($lesson), [], $this->headers())
            ->assertStatus(202)->assertJsonPath('data.video.transcode_status', 'processing');

        $this->assertCount(2, $this->sent);
        // The server remembers every video id it has seen: the retry has a new one, and a new callback URL.
        $this->assertNotSame($firstToken, $this->sent[1]['data']['video_id']);
        $this->assertSame($video->fresh()->transcode_token, $this->sent[1]['data']['video_id']);
        $this->assertNotSame($this->callbackPath(0), $this->callbackPath(1));

        // The old callback URL is worthless now; the new one works.
        $this->postJson($this->callbackPath(0), $this->completedPayload($video->fresh()))->assertNotFound();
        $this->postJson($this->callbackPath(1), $this->completedPayload($video->fresh()))->assertOk();
        $this->assertSame(CourseVideoTranscodeStatus::Completed, $video->fresh()->transcode_status);
    }

    public function test_a_409_means_our_fresh_token_was_already_accepted_so_the_video_is_processing(): void
    {
        // A retry of the same job after a timeout: the first try got through.
        $this->serverAnswer = 409;

        $lesson = $this->addVideoLessonViaApi();
        $video = $lesson->video->refresh();

        $this->assertSame(CourseVideoTranscodeStatus::Processing, $video->transcode_status);
        $this->assertNull($video->transcode_error);

        // And the callback the first try started is accepted.
        $this->postJson($this->callbackPath(), $this->completedPayload($video))->assertOk();
        $this->assertSame(CourseVideoTranscodeStatus::Completed, $video->fresh()->transcode_status);
        $this->assertSame(3, CourseVideoQuality::query()->count());
    }

    public function test_a_dead_server_fails_the_video_but_not_the_lesson(): void
    {
        $this->serverAnswer = 500;
        Queue::fake();
        $video = $this->addVideoLessonViaApi()->video;
        $secret = Queue::pushed(RequestCourseVideoTranscodeJob::class)->first()->secret;

        // The queue gives up after the last try and calls failed().
        $job = new RequestCourseVideoTranscodeJob($video->id, $secret);
        try {
            $job->handle(app(CourseVideoTranscodeService::class));
            $this->fail('A server error must reach the queue.');
        } catch (\RuntimeException $e) {
            $job->failed($e);
        }

        $video->refresh();
        $this->assertSame(CourseVideoTranscodeStatus::Failed, $video->transcode_status);
        $this->assertStringContainsString('answered 500', $video->transcode_error);
    }

    public function test_a_died_download_deletes_only_its_own_files_never_those_of_a_completed_row(): void
    {
        $video = $this->addVideoLessonViaApi()->video->refresh();
        $disk = Storage::disk('local');
        $service = app(CourseVideoTranscodeService::class);
        $token = (string) $video->transcode_token;
        $dir = "course-videos/transcoded/{$video->id}/{$token}";

        // Still its own: failed, files gone.
        $video->forceFill(['transcode_status' => CourseVideoTranscodeStatus::Downloading->value])->save();
        $disk->put("{$dir}/360p.mp4", 'x');
        $service->downloadFailed($video->id, $token, new \RuntimeException('killed'));
        $this->assertSame(CourseVideoTranscodeStatus::Failed, $video->fresh()->transcode_status);
        $this->assertSame([], $disk->allFiles($dir));

        // Completed meanwhile (a committed row points at the files): untouched.
        $video->forceFill(['transcode_status' => CourseVideoTranscodeStatus::Completed->value])->save();
        $disk->put("{$dir}/360p.mp4", 'x');
        CourseVideoQuality::query()->create(['course_video_id' => $video->id, 'quality' => '360p', 'path' => "{$dir}/360p.mp4", 'size_bytes' => 1]);
        $service->downloadFailed($video->id, $token, new \RuntimeException('killed late'));
        $this->assertSame(CourseVideoTranscodeStatus::Completed, $video->fresh()->transcode_status);
        $this->assertSame(["{$dir}/360p.mp4"], $disk->allFiles($dir));

        // Taken over by another request, nothing stored for this token: its leftovers go.
        CourseVideoQuality::query()->delete();
        $video->forceFill(['transcode_status' => CourseVideoTranscodeStatus::Processing->value, 'transcode_token' => (string) Str::uuid()])->save();
        $service->downloadFailed($video->id, $token, new \RuntimeException('killed'));
        $this->assertSame(CourseVideoTranscodeStatus::Processing, $video->fresh()->transcode_status);
        $this->assertSame([], $disk->allFiles($dir));
    }

    public function test_a_committed_retry_removes_the_old_rows_and_files(): void
    {
        $lesson = $this->addVideoLessonViaApi();
        $video = $lesson->video;
        $this->postJson($this->callbackPath(), $this->completedPayload($video))->assertOk();
        $oldDir = "course-videos/transcoded/{$video->id}/{$video->transcode_token}";

        $this->postJson($this->retryUrl($lesson), [], $this->headers())->assertStatus(202);

        $this->assertSame(0, CourseVideoQuality::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles($oldDir));
    }

    public function test_the_old_files_are_deleted_only_after_the_retry_committed(): void
    {
        $lesson = $this->addVideoLessonViaApi();
        $video = $lesson->video;
        $this->postJson($this->callbackPath(), $this->completedPayload($video))->assertOk();
        $oldDir = "course-videos/transcoded/{$video->id}/{$video->transcode_token}";
        $this->assertNotEmpty(Storage::disk('local')->allFiles($oldDir));

        // The new request cannot be saved: nothing is deleted, rows and files stay.
        CourseVideo::saving(fn () => throw new \RuntimeException('db down'));
        try {
            app(CourseVideoTranscodeService::class)->retry($lesson->fresh());
            $this->fail('The retry should have failed.');
        } catch (\RuntimeException $e) {
            $this->assertSame('db down', $e->getMessage());
        }
        $this->assertSame(3, CourseVideoQuality::query()->count());
        $this->assertCount(3, Storage::disk('local')->allFiles($oldDir));
    }

    public function test_the_request_job_retries_a_server_error_but_never_a_422(): void
    {
        $this->serverAnswer = 500;
        Queue::fake();
        $video = $this->addVideoLessonViaApi()->video;
        Queue::assertPushed(RequestCourseVideoTranscodeJob::class);
        $secret = Queue::pushed(RequestCourseVideoTranscodeJob::class)->first()->secret;

        $job = new RequestCourseVideoTranscodeJob($video->id, $secret);
        $job->setJob(\Mockery::mock(DatabaseJob::class)->shouldIgnoreMissing());

        // 500: thrown, so the queue retries it; the video is still waiting.
        try {
            $job->handle(app(CourseVideoTranscodeService::class));
            $this->fail('A server error must reach the queue so it retries.');
        } catch (\RuntimeException $e) {
            $this->assertSame(500, $e->getCode());
        }
        $this->assertSame(CourseVideoTranscodeStatus::Pending, $video->fresh()->transcode_status);

        // 422: failed at once, nothing thrown, no retry.
        $this->serverAnswer = 422;
        $job->handle(app(CourseVideoTranscodeService::class));
        $this->assertSame(CourseVideoTranscodeStatus::Failed, $video->fresh()->transcode_status);
        $this->assertStringContainsString('answered 422', $video->fresh()->transcode_error);
    }

    public function test_retry_is_refused_when_not_set_up_or_the_lesson_is_a_quiz(): void
    {
        $lesson = $this->addVideoLessonViaApi();
        $quiz = $this->addQuizLesson($this->course);

        $this->postJson("/api/v1/courses/{$this->course->id}/lessons/{$quiz->id}/transcode", [], $this->headers())
            ->assertUnprocessable()->assertJsonPath('error.code', 'TRANSCODE_NO_VIDEO');

        config(['toolbox.courses.transcoding.url' => '']);
        $this->postJson($this->retryUrl($lesson), [], $this->headers())
            ->assertStatus(409)->assertJsonPath('error.code', 'TRANSCODING_DISABLED');

        $this->postJson("/api/v1/courses/{$this->course->id}/lessons/999/transcode", [], $this->headers())->assertNotFound();
    }

    public function test_the_sweep_fails_requests_that_never_got_an_answer_downloads_included(): void
    {
        $lesson = $this->addVideoLessonViaApi();
        $video = $lesson->video;
        $other = $this->addVideoLessonViaApi()->video;
        $other->forceFill(['transcode_status' => CourseVideoTranscodeStatus::Downloading])->save();

        $this->artisan('courses:transcode-sweep')->assertSuccessful();
        $this->assertSame(CourseVideoTranscodeStatus::Processing, $video->fresh()->transcode_status);

        $this->travel(25)->hours();
        $this->artisan('courses:transcode-sweep')->expectsOutput('Marked 2 stuck video(s) as failed.')->assertSuccessful();
        $this->assertSame(CourseVideoTranscodeStatus::Failed, $video->fresh()->transcode_status);
        $this->assertSame(CourseVideoTranscodeStatus::Failed, $other->fresh()->transcode_status);

        // A stuck request may be retried.
        $this->postJson($this->retryUrl($lesson), [], $this->headers())->assertStatus(202);
    }

    public function test_the_upload_prune_keeps_qualities_and_removes_them_with_an_unused_video(): void
    {
        $lesson = $this->addVideoLessonViaApi();
        $video = $lesson->video;
        $this->postJson($this->callbackPath(), $this->completedPayload($video))->assertOk();
        $path = $video->qualities()->where('quality', '480p')->value('path');

        $this->travel(48)->hours();
        $this->artisan('courses:prune-uploads')->assertSuccessful();
        Storage::disk('local')->assertExists($path);

        // A video no lesson uses goes, with its qualities.
        CourseLesson::query()->whereKey($lesson->id)->update(['video_id' => null]);
        $this->artisan('courses:prune-uploads')->assertSuccessful();
        Storage::disk('local')->assertMissing($path);
        $this->assertSame(0, CourseVideoQuality::query()->count());
    }

    public function test_the_service_does_nothing_when_not_set_up(): void
    {
        config(['toolbox.courses.transcoding.url' => '']);
        $video = CourseVideo::query()->create([
            'path' => 'x.mp4', 'file_name' => 'x.mp4', 'mime_type' => 'video/mp4', 'size_bytes' => 1, 'duration_seconds' => 1, 'height' => 1080,
        ]);

        app(CourseVideoTranscodeService::class)->queue($video);

        $this->assertSame(CourseVideoTranscodeStatus::None, $video->fresh()->transcode_status);
        $this->assertSame([], $this->sent);
    }
}
