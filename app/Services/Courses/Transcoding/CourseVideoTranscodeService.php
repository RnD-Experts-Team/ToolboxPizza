<?php

namespace App\Services\Courses\Transcoding;

use App\Enums\CourseVideoTranscodeStatus;
use App\Exceptions\CourseException;
use App\Jobs\DownloadCourseVideoQualitiesJob;
use App\Jobs\RequestCourseVideoTranscodeJob;
use App\Models\CourseLesson;
use App\Models\CourseVideo;
use App\Models\CourseVideoQuality;
use App\Services\Courses\CourseVideoStreamService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Lower qualities for course videos, from the transcoding server.
 *
 *   new video ─ queue() ─▶ RequestCourseVideoTranscodeJob ─ send() ─▶ server
 *                 pending                                   processing
 *   server ─ POST /api/transcode/course-videos/{secret} ─ callback()
 *          ─▶ downloading ─▶ DownloadCourseVideoQualitiesJob ─ storeQualities()
 *                                                    ─▶ completed | failed
 *
 * The learner picks one of three levels (LEVELS). `low` and `medium` are the
 * 360p and 480p files, and only when the original is taller than that - a
 * file is never made bigger than its source. `high` is the original when it
 * is no taller than 720p, otherwise the 720p file (the original until it is
 * ready). The original always stays and always plays: a learner never waits
 * for any of this, and a failure only means "no extra qualities".
 *
 * Every request is new to the server: it refuses a repeated video id for
 * good (409, whatever became of the first), so each one carries a fresh
 * token and a fresh callback secret, kept here only as a sha256. A retry
 * therefore makes every earlier callback URL and download worthless, and
 * each step below moves the status with one compare-and-set, so duplicate
 * callbacks and slow jobs from an earlier request change nothing.
 */
class CourseVideoTranscodeService
{
    public const ROOT = 'course-videos/transcoded';

    /** Level => height in pixels, low to high. */
    public const LEVELS = ['low' => 360, 'medium' => 480, 'high' => 720];

    /** The server's single worker may queue the video for hours before it fetches it. */
    private const SOURCE_URL_HOURS = 24;

    /** No answer after this long → failed (courses:transcode-sweep): the source link has expired by then. */
    private const STUCK_HOURS = 24;

    public function __construct(
        private readonly TranscodingClient $client,
        private readonly CourseVideoStreamService $streams,
    ) {}

    /**
     * The qualities worth making for a source this tall. None when it is no
     * taller than the lowest one; an unknown height gets the two lower ones.
     *
     * @return array<int, string> "360p", "480p", "720p"
     */
    public function qualitiesFor(?int $height): array
    {
        $qualities = [];
        foreach (self::LEVELS as $pixels) {
            if ($height === null ? $pixels < self::LEVELS['high'] : $height > $pixels) {
                $qualities[] = $pixels.'p';
            }
        }

        return $qualities;
    }

    /**
     * Marks a new (or retried) video `pending` and sends it after the current
     * transaction commits. Does nothing while transcoding is not set up; a
     * video with nothing to make is `none` and no request is sent.
     */
    public function queue(CourseVideo $video): void
    {
        if (! $this->client->configured()) {
            return;
        }

        $request = $this->qualitiesFor($video->height) !== [];
        $secret = Str::random(48);

        $video->forceFill([
            'transcode_status' => $request ? CourseVideoTranscodeStatus::Pending : CourseVideoTranscodeStatus::None,
            'transcode_token' => $request ? (string) Str::uuid() : null,
            'transcode_secret_hash' => $request ? hash('sha256', $secret) : null,
            'transcode_requested_at' => $request ? now() : null,
            'transcode_finished_at' => null,
            'transcode_error' => null,
        ])->save();

        if ($request) {
            RequestCourseVideoTranscodeJob::dispatch($video->id, $secret);
        }
    }

    /**
     * The job's work: hand the video to the server.
     *
     * @throws Throwable the server refused or was unreachable
     */
    public function send(int $videoId, string $secret): void
    {
        $video = CourseVideo::query()->find($videoId);
        $hash = hash('sha256', $secret);

        // Gone, retried since (another secret), or already answered.
        if (! $video
            || $video->transcode_status !== CourseVideoTranscodeStatus::Pending
            || ! hash_equals((string) $video->transcode_secret_hash, $hash)) {
            return;
        }

        try {
            $this->client->request([
                'video_id' => (string) $video->transcode_token,
                'video_url' => $this->streams->sourceUrl($video, $this->publicUrl(), self::SOURCE_URL_HOURS),
                'callback_url' => $this->publicUrl().route('api.transcode.course-videos.callback', ['secret' => $secret], false),
                'qualities' => $this->qualitiesFor($video->height),
            ]);
        } catch (Throwable $e) {
            // The server refuses a video id it has seen, and this one is fresh
            // (new token per request): a 409 means an earlier try of THIS job
            // got through (then timed out, or failed after the answer). It is
            // accepted; carry on as if this call had answered 202.
            if ($e->getCode() !== 409) {
                throw $e;
            }
        }

        // The callback may already have come in; then this changes nothing.
        $this->move($videoId, $hash, [CourseVideoTranscodeStatus::Pending], ['transcode_status' => CourseVideoTranscodeStatus::Processing->value]);
    }

    /** The request job gave up (or the server refused for good). */
    public function sendFailed(int $videoId, string $secret, Throwable $e): void
    {
        $this->move(
            $videoId,
            hash('sha256', $secret),
            [CourseVideoTranscodeStatus::Pending, CourseVideoTranscodeStatus::Processing],
            $this->failure('Could not reach the transcoding server: '.$e->getMessage()),
        );
    }

    /**
     * The server's callback (unsigned: the secret in the URL and our project
     * key are all it proves). It answers fast: the downloading is a job.
     *
     * Only `status` and `error` of the body are used. Where the files are is
     * ours to build (TranscodingClient::downloadUrl), never the callback's to say.
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws NotFoundHttpException no video has this secret (unknown, or retried since)
     * @throws AccessDeniedHttpException wrong project key or video id
     */
    public function callback(string $secret, array $payload): void
    {
        $hash = hash('sha256', $secret);
        $video = CourseVideo::query()->where('transcode_secret_hash', $hash)->first();
        if (! $video) {
            throw new NotFoundHttpException('Unknown transcoding callback.');
        }

        if (! hash_equals((string) config('toolbox.courses.transcoding.project_key'), (string) ($payload['project_key'] ?? ''))
            || ! hash_equals((string) $video->transcode_token, (string) ($payload['video_id'] ?? ''))) {
            throw new AccessDeniedHttpException('Invalid transcoding callback.');
        }

        $waiting = [CourseVideoTranscodeStatus::Pending, CourseVideoTranscodeStatus::Processing];

        if (($payload['status'] ?? null) !== 'completed') {
            $this->move($video->id, $hash, $waiting, $this->failure('The transcoding server failed: '.(string) ($payload['error'] ?? 'no reason given')));

            return;
        }

        // Only the callback that wins this swap starts the download.
        if ($this->move($video->id, $hash, $waiting, ['transcode_status' => CourseVideoTranscodeStatus::Downloading->value])) {
            DownloadCourseVideoQualitiesJob::dispatch($video->id, (string) $video->transcode_token, $this->qualitiesFor($video->height));
        }
    }

    /**
     * The download job's work: fetch each quality into the private disk.
     * One good quality is enough to be `completed`; the misses are noted.
     *
     * The files go under the request's own token. If a retry or the sweep
     * took the video over meanwhile, the closing update finds another status
     * or token and this job's files are deleted instead of used.
     *
     * @param  array<int, string>  $qualities  "360p", "480p", ...
     */
    public function storeQualities(int $videoId, string $token, array $qualities): void
    {
        $video = CourseVideo::query()->find($videoId);
        if (! $video || ! $this->downloading($video, $token)) {
            return;
        }

        $disk = Storage::disk((string) config('toolbox.courses.video_disk'));
        $dir = self::ROOT."/{$video->id}/{$token}";
        $stored = [];
        $missed = [];

        foreach ($qualities as $quality) {
            $tmp = tempnam(sys_get_temp_dir(), 'course-quality-');

            try {
                $this->client->download($this->client->downloadUrl($token, $quality), $tmp);

                $size = (int) filesize($tmp);
                $mime = $size > 0 ? (string) (new \finfo(FILEINFO_MIME_TYPE))->file($tmp) : '';
                if ($size === 0 || $mime !== 'video/mp4') {
                    throw new \RuntimeException("not an MP4 ({$mime}, {$size} bytes)");
                }

                $stream = fopen($tmp, 'rb');
                try {
                    $disk->writeStream("{$dir}/{$quality}.mp4", $stream);
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }
                $stored[$quality] = ['path' => "{$dir}/{$quality}.mp4", 'size_bytes' => $size];
            } catch (Throwable $e) {
                $missed[] = "{$quality}: {$e->getMessage()}";
                Log::warning('[transcode] quality download failed', ['video_id' => $video->id, 'quality' => $quality, 'error' => $e->getMessage()]);
            } finally {
                @unlink($tmp);
            }
        }

        if ($stored === []) {
            $this->closeDownload($video->id, $token, $this->failure('No quality could be downloaded. '.implode('; ', $missed)));

            return;
        }

        $won = DB::transaction(function () use ($video, $token, $stored, $missed) {
            $done = $this->closeDownload($video->id, $token, [
                'transcode_status' => CourseVideoTranscodeStatus::Completed->value,
                'transcode_finished_at' => now(),
                'transcode_error' => $missed === [] ? null : mb_substr('Missing: '.implode('; ', $missed), 0, 500),
            ]);

            if ($done) {
                foreach ($stored as $quality => $file) {
                    CourseVideoQuality::query()->updateOrCreate(['course_video_id' => $video->id, 'quality' => $quality], $file);
                }
            }

            return $done;
        });

        if (! $won) {
            $disk->deleteDirectory($dir);
        }
    }

    /** The download job died (timeout, crash). */
    public function downloadFailed(int $videoId, string $token, Throwable $e): void
    {
        $owned = $this->closeDownload($videoId, $token, $this->failure('The download stopped: '.$e->getMessage()));

        // Only files nobody uses: this job still owned the video (now failed),
        // or it lost it and no stored quality points into its directory. Never
        // the files a committed `completed` row points to.
        $dir = self::ROOT."/{$videoId}/{$token}";
        if ($owned || ! CourseVideoQuality::query()->where('course_video_id', $videoId)->where('path', 'like', "{$dir}/%")->exists()) {
            Storage::disk((string) config('toolbox.courses.video_disk'))->deleteDirectory($dir);
        }
    }

    /**
     * HQ's "try again" (POST courses/{id}/lessons/{id}/transcode): drops what
     * was stored and asks the server again, as a new request.
     */
    public function retry(CourseLesson $lesson): CourseVideo
    {
        if (! $this->client->configured()) {
            throw CourseException::transcodingDisabled();
        }

        $video = $lesson->isVideo() ? $lesson->video : null;
        if (! $video) {
            throw CourseException::transcodeNoVideo();
        }

        if ($video->transcode_status->isRunning() && ! $this->isStuck($video)) {
            throw CourseException::transcodeRunning($video->transcode_status->value);
        }

        // The old files go only once the new request is committed: a rollback
        // must not leave rows pointing at deleted files.
        $oldToken = $video->transcode_token;
        $oldPaths = CourseVideoQuality::query()->where('course_video_id', $video->id)->pluck('path')->all();

        DB::transaction(function () use ($video) {
            CourseVideoQuality::query()->where('course_video_id', $video->id)->delete();
            $this->queue($video);
        });

        $disk = Storage::disk((string) config('toolbox.courses.video_disk'));
        $disk->delete($oldPaths);
        if ($oldToken !== null) {
            $disk->deleteDirectory(self::ROOT."/{$video->id}/{$oldToken}");
        }

        return $video->refresh();
    }

    /**
     * courses:transcode-sweep: a request still unfinished after STUCK_HOURS
     * becomes `failed`, so the admin sees it and can retry.
     */
    public function sweep(): int
    {
        return CourseVideo::query()
            ->whereIn('transcode_status', $this->running())
            ->where('transcode_requested_at', '<', now()->subHours(self::STUCK_HOURS))
            ->update($this->failure('No result from the transcoding server within '.self::STUCK_HOURS.' hours.'));
    }

    /**
     * The levels a player offers, low to high, each with its own signed link.
     * A level is listed only when it has a file of its own; `high` always is.
     * Needs `qualities` loaded.
     *
     * @return array<int, array{key: string, label: string, stream_url: string}>
     */
    public function presentQualities(CourseVideo $video, int $userId): array
    {
        $files = $video->qualities->pluck('quality')->flip();
        $levels = [];

        foreach (['low', 'medium'] as $key) {
            $quality = self::LEVELS[$key].'p';
            if ($files->has($quality)) {
                $levels[] = ['key' => $key, 'label' => $quality, 'stream_url' => $this->streams->url($video, $userId, $quality)];
            }
        }

        $high = self::LEVELS['high'].'p';
        $transcoded = $video->height !== null && $video->height > self::LEVELS['high'] && $files->has($high);
        $levels[] = [
            'key' => 'high',
            'label' => $transcoded ? $high : 'Original',
            'stream_url' => $this->streams->url($video, $userId, $transcoded ? $high : null),
        ];

        return $levels;
    }

    /**
     * HQ's view of a video's transcoding.
     *
     * @return array{transcode_status: string, transcode_error: ?string, qualities: array<int, array{key: string, label: string, stream_url: string}>}
     */
    public function presentForAdmin(CourseVideo $video, int $userId): array
    {
        return [
            'transcode_status' => $video->transcode_status->value,
            'transcode_error' => $video->transcode_error,
            'qualities' => $this->presentQualities($video, $userId),
        ];
    }

    public function isStuck(CourseVideo $video): bool
    {
        return $video->transcode_requested_at === null || $video->transcode_requested_at->lt(now()->subHours(self::STUCK_HOURS));
    }

    private function downloading(CourseVideo $video, string $token): bool
    {
        return $video->transcode_status === CourseVideoTranscodeStatus::Downloading
            && hash_equals((string) $video->transcode_token, $token);
    }

    /** Ends a download, only if this request still owns the video. */
    private function closeDownload(int $videoId, string $token, array $changes): bool
    {
        return CourseVideo::query()
            ->whereKey($videoId)
            ->where('transcode_status', CourseVideoTranscodeStatus::Downloading->value)
            ->where('transcode_token', $token)
            ->update($changes) === 1;
    }

    /**
     * Moves a video from one of the statuses to another, only while its
     * callback secret is still this request's. Whether it moved is the answer.
     *
     * @param  array<int, CourseVideoTranscodeStatus>  $from
     * @param  array<string, mixed>  $changes
     */
    private function move(int $videoId, string $secretHash, array $from, array $changes): bool
    {
        return CourseVideo::query()
            ->whereKey($videoId)
            ->where('transcode_secret_hash', $secretHash)
            ->whereIn('transcode_status', array_map(fn (CourseVideoTranscodeStatus $s) => $s->value, $from))
            ->update($changes) === 1;
    }

    /** @return array<string, mixed> */
    private function failure(string $error): array
    {
        return [
            'transcode_status' => CourseVideoTranscodeStatus::Failed->value,
            'transcode_finished_at' => now(),
            'transcode_error' => mb_substr($error, 0, 500),
        ];
    }

    /** @return array<int, string> */
    private function running(): array
    {
        return array_values(array_map(
            fn (CourseVideoTranscodeStatus $s) => $s->value,
            array_filter(CourseVideoTranscodeStatus::cases(), fn (CourseVideoTranscodeStatus $s) => $s->isRunning()),
        ));
    }

    private function publicUrl(): string
    {
        return rtrim((string) config('app.url'), '/');
    }
}
