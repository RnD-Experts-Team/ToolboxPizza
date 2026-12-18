<?php

namespace App\Jobs;

use App\Services\Courses\Transcoding\CourseVideoTranscodeService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Hands one course video to the transcoding server. Retried with a growing
 * pause; after the last try the video is `failed` (the admin can retry).
 * A 422 is never retried: the server will not accept that request.
 *
 * On the `long` connection with the download job, so one worker serves both.
 */
class RequestCourseVideoTranscodeJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    /** @var array<int, int> */
    public array $backoff = [60, 300];

    public function __construct(public readonly int $videoId, public readonly string $secret)
    {
        $this->onConnection('long');
    }

    public function handle(CourseVideoTranscodeService $transcoding): void
    {
        try {
            $transcoding->send($this->videoId, $this->secret);
        } catch (Throwable $e) {
            // Refused for good (422): record it, the admin can try again.
            if ($e->getCode() === 422) {
                $transcoding->sendFailed($this->videoId, $this->secret, $e);

                return;
            }

            throw $e;
        }
    }

    public function failed(Throwable $e): void
    {
        app(CourseVideoTranscodeService::class)->sendFailed($this->videoId, $this->secret, $e);
    }
}
