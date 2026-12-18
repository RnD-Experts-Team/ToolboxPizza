<?php

namespace App\Jobs;

use App\Services\Courses\Transcoding\CourseVideoTranscodeService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Fetches the finished qualities from the transcoding server into our private
 * disk, after its callback. Outside the callback request on purpose: a big
 * video takes minutes to download.
 */
class DownloadCourseVideoQualitiesJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 3900;

    /**
     * @param  array<string, string>  $urls  quality => url on the transcoding server
     */
    public function __construct(public readonly int $videoId, public readonly array $urls) {}

    public function handle(CourseVideoTranscodeService $transcoding): void
    {
        $transcoding->storeQualities($this->videoId, $this->urls);
    }
}
