<?php

namespace App\Console\Commands;

use App\Services\Courses\Transcoding\CourseVideoTranscodeService;
use Illuminate\Console\Command;

/**
 * A video sent to the transcoding server with no answer after
 * toolbox.courses.transcoding.stuck_hours becomes `failed`, so the admin sees
 * it and can press "try again". The original plays either way.
 */
class SweepCourseTranscodesCommand extends Command
{
    protected $signature = 'courses:transcode-sweep';

    protected $description = 'Mark course videos whose transcoding never answered as failed';

    public function handle(CourseVideoTranscodeService $transcoding): int
    {
        $count = $transcoding->sweep();
        $this->info("Marked {$count} stuck video(s) as failed.");

        return self::SUCCESS;
    }
}
