<?php

namespace App\Jobs;

use App\Services\Courses\Transcoding\CourseVideoTranscodeService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Fetches the finished qualities from the transcoding server into our private
 * disk, after its callback. Outside the callback request on purpose: a big
 * video takes minutes to download.
 *
 * On the `long` connection, whose retry_after (4000) is above $timeout: a
 * shorter one would hand this still-running job to a second worker.
 */
class DownloadCourseVideoQualitiesJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 3900;

    /**
     * @param  array<int, string>  $qualities  "360p", "480p", ...
     */
    public function __construct(
        public readonly int $videoId,
        public readonly string $token,
        public readonly array $qualities,
    ) {
        $this->onConnection('long');
    }

    public function handle(CourseVideoTranscodeService $transcoding): void
    {
        $transcoding->storeQualities($this->videoId, $this->token, $this->qualities);
    }

    public function failed(Throwable $e): void
    {
        app(CourseVideoTranscodeService::class)->downloadFailed($this->videoId, $this->token, $e);
    }
}
