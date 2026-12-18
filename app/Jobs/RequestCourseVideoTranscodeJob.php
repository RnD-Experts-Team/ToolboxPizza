<?php

namespace App\Jobs;

use App\Services\Courses\Transcoding\CourseVideoTranscodeService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Hands one course video to the transcoding server. Retried with a growing
 * pause; after the last try the video is `failed` (the admin can retry).
 */
class RequestCourseVideoTranscodeJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [60, 300];

    public function __construct(public readonly int $videoId, public readonly string $secret) {}

    public function handle(CourseVideoTranscodeService $transcoding): void
    {
        try {
            $transcoding->send($this->videoId, $this->secret);
        } catch (Throwable $e) {
            // On the `sync` connection this runs inside the admin's own request
            // (adding the lesson): a dead server must not turn that into a 500.
            // There is no retry there anyway - record it and let the admin retry.
            if ($this->job?->getConnectionName() === 'sync' || $this->job === null) {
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
