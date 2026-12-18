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
use Illuminate\Support\Collection;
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
 *          ─▶ DownloadCourseVideoQualitiesJob ─ storeQualities() ─▶ completed | failed
 *
 * The original always stays and always plays: a learner never waits for any
 * of this, and a failure only means "no extra qualities".
 *
 * The callback is proved twice: our project key in its body (what the old
 * system checked) AND a random secret inside the callback URL we handed out,
 * kept here only as a sha256. Each request gets a fresh secret, so a retry
 * makes the previous callback URL worthless.
 */
class CourseVideoTranscodeService
{
    public const ROOT = 'course-videos/transcoded';

    public function __construct(
        private readonly TranscodingClient $client,
        private readonly CourseVideoStreamService $streams,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('toolbox.courses.transcoding.enabled');
    }

    /**
     * Marks a new (or retried) video `pending` and sends it after the current
     * transaction commits. Does nothing while transcoding is off.
     */
    public function queue(CourseVideo $video): void
    {
        if (! $this->enabled()) {
            return;
        }

        $secret = Str::random(48);

        $video->forceFill([
            'transcode_status' => CourseVideoTranscodeStatus::Pending,
            // Kept across retries: the server dedupes on it, and a finished
            // job then answers 409 "completed" instead of working again.
            'transcode_token' => $video->transcode_token ?? (string) Str::uuid(),
            'transcode_secret_hash' => hash('sha256', $secret),
            'transcode_requested_at' => now(),
            'transcode_finished_at' => null,
            'transcode_error' => null,
        ])->save();

        RequestCourseVideoTranscodeJob::dispatch($video->id, $secret)
            ->onConnection($this->connection())
            ->afterCommit();
    }

    /**
     * The job's work: hand the video to the server.
     *
     * @throws Throwable the server refused or was unreachable (the job retries)
     */
    public function send(int $videoId, string $secret): void
    {
        $video = CourseVideo::query()->find($videoId);

        // Gone, retried since (another secret), or already answered.
        if (! $video
            || $video->transcode_status !== CourseVideoTranscodeStatus::Pending
            || ! hash_equals((string) $video->transcode_secret_hash, hash('sha256', $secret))) {
            return;
        }

        $cfg = (array) config('toolbox.courses.transcoding');

        $answer = $this->client->request([
            'video_id' => (string) $video->transcode_token,
            'video_url' => $this->streams->sourceUrl($video, $this->publicUrl(), (int) $cfg['source_url_hours']),
            'callback_url' => $this->publicUrl().route('api.transcode.course-videos.callback', ['secret' => $secret], false),
            'qualities' => array_values((array) $cfg['qualities']),
        ]);

        if ($answer === TranscodingClient::ALREADY_DONE) {
            // No callback will come: fetch the finished files ourselves.
            $urls = [];
            foreach ((array) $cfg['qualities'] as $quality) {
                $urls[$quality] = $this->client->downloadUrl((string) $video->transcode_token, $quality);
            }
            $this->markProcessing($video->id);
            $this->storeQualities($video->id, $urls);

            return;
        }

        $this->markProcessing($video->id);
    }

    /** The request job gave up after its retries. */
    public function sendFailed(int $videoId, string $secret, Throwable $e): void
    {
        CourseVideo::query()
            ->whereKey($videoId)
            ->where('transcode_secret_hash', hash('sha256', $secret))
            ->whereIn('transcode_status', [CourseVideoTranscodeStatus::Pending->value, CourseVideoTranscodeStatus::Processing->value])
            ->update([
                'transcode_status' => CourseVideoTranscodeStatus::Failed->value,
                'transcode_finished_at' => now(),
                'transcode_error' => mb_substr('Could not reach the transcoding server: '.$e->getMessage(), 0, 500),
            ]);
    }

    /**
     * The server's callback. Answers fast: the downloading happens in a job.
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws NotFoundHttpException no video has this secret (unknown, or retried since)
     * @throws AccessDeniedHttpException wrong project key or video id
     */
    public function callback(string $secret, array $payload): void
    {
        $video = CourseVideo::query()->where('transcode_secret_hash', hash('sha256', $secret))->first();
        if (! $video) {
            throw new NotFoundHttpException('Unknown transcoding callback.');
        }

        $projectKey = (string) config('toolbox.courses.transcoding.project_key');
        if (! hash_equals($projectKey, (string) ($payload['project_key'] ?? ''))
            || ! hash_equals((string) $video->transcode_token, (string) ($payload['video_id'] ?? ''))) {
            throw new AccessDeniedHttpException('Invalid transcoding callback.');
        }

        // A late or repeated callback for a video already settled changes nothing.
        if (! $video->transcode_status->isRunning()) {
            return;
        }

        if (($payload['status'] ?? null) !== 'completed') {
            $this->markFailed($video->id, 'The transcoding server failed: '.mb_substr((string) ($payload['error'] ?? 'no reason given'), 0, 400));

            return;
        }

        $urls = [];
        foreach ((array) ($payload['download_urls'] ?? []) as $quality => $url) {
            if (is_string($quality) && preg_match('/^\d{3,4}p$/', $quality) && is_string($url) && $this->client->isServerUrl($url)) {
                $urls[$quality] = $url;
            }
        }

        if ($urls === []) {
            $this->markFailed($video->id, 'The transcoding server sent no usable download links.');

            return;
        }

        $this->markProcessing($video->id);

        DownloadCourseVideoQualitiesJob::dispatch($video->id, $urls)->onConnection($this->connection());
    }

    /**
     * The download job's work: fetch each quality into the private disk.
     * One good quality is enough to be `completed`; the misses are noted.
     *
     * @param  array<string, string>  $urls  quality => url on the transcoding server
     */
    public function storeQualities(int $videoId, array $urls): void
    {
        $video = CourseVideo::query()->find($videoId);
        if (! $video || ! $video->transcode_status->isRunning()) {
            return;
        }

        $disk = Storage::disk((string) config('toolbox.courses.video_disk'));
        $stored = [];
        $missed = [];

        foreach ($urls as $quality => $url) {
            $tmp = tempnam(sys_get_temp_dir(), 'course-quality-');

            try {
                $this->client->download($url, $tmp);

                $size = (int) filesize($tmp);
                $mime = $size > 0 ? (string) (new \finfo(FILEINFO_MIME_TYPE))->file($tmp) : '';
                if ($size === 0 || $mime !== 'video/mp4') {
                    throw new \RuntimeException("not an MP4 ({$mime}, {$size} bytes)");
                }

                $path = self::ROOT."/{$video->id}/{$quality}.mp4";
                $stream = fopen($tmp, 'rb');
                $disk->writeStream($path, $stream);
                if (is_resource($stream)) {
                    fclose($stream);
                }

                CourseVideoQuality::query()->updateOrCreate(
                    ['course_video_id' => $video->id, 'quality' => $quality],
                    ['path' => $path, 'size_bytes' => $size],
                );
                $stored[] = $quality;
            } catch (Throwable $e) {
                $missed[] = "{$quality}: {$e->getMessage()}";
                Log::warning('[transcode] quality download failed', ['video_id' => $video->id, 'quality' => $quality, 'error' => $e->getMessage()]);
            } finally {
                @unlink($tmp);
            }
        }

        if ($stored === []) {
            $this->markFailed($video->id, mb_substr('No quality could be downloaded. '.implode('; ', $missed), 0, 500));

            return;
        }

        $video->forceFill([
            'transcode_status' => CourseVideoTranscodeStatus::Completed,
            'transcode_finished_at' => now(),
            'transcode_error' => $missed === [] ? null : mb_substr('Missing: '.implode('; ', $missed), 0, 500),
        ])->save();
    }

    /**
     * HQ's "try again" (POST courses/{id}/lessons/{id}/transcode): drops what
     * was stored and asks the server again.
     */
    public function retry(CourseLesson $lesson): CourseVideo
    {
        if (! $this->enabled()) {
            throw CourseException::transcodingDisabled();
        }

        $video = $lesson->isVideo() ? $lesson->video : null;
        if (! $video) {
            throw CourseException::transcodeNoVideo();
        }

        if ($video->transcode_status->isRunning() && ! $this->isStuck($video)) {
            throw CourseException::transcodeRunning($video->transcode_status->value);
        }

        DB::transaction(function () use ($video) {
            $this->deleteQualities($video);
            $this->queue($video);
        });

        return $video->refresh();
    }

    /**
     * courses:transcode-sweep: a request with no answer after `stuck_hours`
     * becomes `failed`, so the admin sees it and can retry.
     */
    public function sweep(): int
    {
        $hours = (int) config('toolbox.courses.transcoding.stuck_hours');

        return CourseVideo::query()
            ->whereIn('transcode_status', [CourseVideoTranscodeStatus::Pending->value, CourseVideoTranscodeStatus::Processing->value])
            ->where('transcode_requested_at', '<', now()->subHours($hours))
            ->update([
                'transcode_status' => CourseVideoTranscodeStatus::Failed->value,
                'transcode_finished_at' => now(),
                'transcode_error' => "No answer from the transcoding server within {$hours} hours.",
            ]);
    }

    /** Removes every stored quality of a video, rows and files. */
    public function deleteQualities(CourseVideo $video): void
    {
        Storage::disk((string) config('toolbox.courses.video_disk'))->deleteDirectory(self::ROOT."/{$video->id}");
        CourseVideoQuality::query()->where('course_video_id', $video->id)->delete();
    }

    /**
     * HQ's view of a video's qualities.
     *
     * @return array{transcode_status: string, qualities: array<int, string>, transcode_error: ?string}
     */
    public function presentForAdmin(CourseVideo $video): array
    {
        return [
            'transcode_status' => $video->transcode_status->value,
            'qualities' => $this->sorted($video)->pluck('quality')->all(),
            'transcode_error' => $video->transcode_error,
        ];
    }

    /**
     * The learner's quality menu: each stored quality with its own signed
     * link, best first. Empty until transcoding completes.
     *
     * @return array<int, array{quality: string, stream_url: string}>
     */
    public function presentForPlayer(CourseVideo $video, int $userId): array
    {
        return $this->sorted($video)
            ->map(fn (CourseVideoQuality $q) => [
                'quality' => $q->quality,
                'stream_url' => $this->streams->url($video, $userId, $q->quality),
            ])
            ->values()->all();
    }

    public function isStuck(CourseVideo $video): bool
    {
        $hours = (int) config('toolbox.courses.transcoding.stuck_hours');

        return $video->transcode_requested_at === null || $video->transcode_requested_at->lt(now()->subHours($hours));
    }

    /** @return Collection<int, CourseVideoQuality> */
    private function sorted(CourseVideo $video)
    {
        return $video->qualities->sortByDesc(fn (CourseVideoQuality $q) => $q->height())->values();
    }

    private function markProcessing(int $videoId): void
    {
        CourseVideo::query()
            ->whereKey($videoId)
            ->where('transcode_status', CourseVideoTranscodeStatus::Pending->value)
            ->update(['transcode_status' => CourseVideoTranscodeStatus::Processing->value]);
    }

    private function markFailed(int $videoId, string $error): void
    {
        CourseVideo::query()->whereKey($videoId)->update([
            'transcode_status' => CourseVideoTranscodeStatus::Failed->value,
            'transcode_finished_at' => now(),
            'transcode_error' => mb_substr($error, 0, 500),
        ]);
    }

    private function publicUrl(): string
    {
        $url = (string) config('toolbox.courses.transcoding.public_url');

        return $url !== '' ? $url : rtrim((string) config('app.url'), '/');
    }

    private function connection(): ?string
    {
        $c = config('toolbox.courses.transcoding.queue_connection');

        return is_string($c) && $c !== '' ? $c : null;
    }
}
