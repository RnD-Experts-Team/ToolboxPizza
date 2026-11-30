<?php

namespace App\Console\Commands;

use App\Models\CourseLesson;
use App\Models\CourseVideo;
use App\Services\Courses\CourseVideoUploadService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Removes course-video bytes nothing will ever use. ScreensPizza has no such
 * command, so its abandoned chunks stay forever; with no size limit on course
 * videos that would fill the disk.
 *
 * Three passes, each only touching things older than the stale window
 * (config toolbox.courses.upload_stale_hours), so an upload or an assembly in
 * progress right now is never touched:
 *
 *  1. chunk folders no lesson was ever created from;
 *  2. course_videos rows no lesson points at (not even a removed lesson) -
 *     a replaced video, or a lesson insert that rolled back after the row;
 *  3. files in the video folder with no course_videos row at all - an
 *     assembly whose transaction failed and whose cleanup did not run.
 */
class PruneCourseUploadsCommand extends Command
{
    protected $signature = 'courses:prune-uploads
                            {--hours= : Only touch things older than this. Defaults to config.}
                            {--dry-run : Report what would go and change nothing.}';

    protected $description = 'Delete abandoned course-video chunks, unused videos and orphan video files';

    public function handle(CourseVideoUploadService $uploads): int
    {
        $hours = (int) ($this->option('hours') ?? config('toolbox.courses.upload_stale_hours'));
        $dryRun = (bool) $this->option('dry-run');

        if ($hours < 1) {
            $this->error('--hours must be at least 1, or an upload in progress could be deleted.');

            return self::FAILURE;
        }

        $horizon = now()->subHours($hours)->getTimestamp();

        $staleChunkDirs = $this->staleChunkDirectories($horizon);
        $unusedVideos = $this->unusedVideos($hours);
        $orphanFiles = $this->orphanVideoFiles($uploads->videoDisk(), $horizon);

        $this->info("Stale window: {$hours}h.");
        $this->info('  abandoned chunk uploads: '.count($staleChunkDirs));
        $this->info('  videos no lesson uses:   '.$unusedVideos->count());
        $this->info('  video files with no row: '.count($orphanFiles));

        if ($dryRun) {
            $this->warn('Dry run - nothing was deleted.');

            return self::SUCCESS;
        }

        $chunks = Storage::disk('local');
        foreach ($staleChunkDirs as $dir) {
            $chunks->deleteDirectory($dir);
        }

        $videoDisk = Storage::disk($uploads->videoDisk());
        foreach ($unusedVideos as $video) {
            $videoDisk->delete($video->path);
            $video->delete();
        }

        foreach ($orphanFiles as $path) {
            $videoDisk->delete($path);
        }

        $this->info('Done.');

        return self::SUCCESS;
    }

    /**
     * {CHUNK_ROOT}/{userId}/{uploadId} folders whose newest chunk is older than
     * the horizon (an empty folder counts as stale).
     *
     * @return array<int, string>
     */
    private function staleChunkDirectories(int $horizon): array
    {
        $disk = Storage::disk('local');
        $stale = [];

        foreach ($disk->directories(CourseVideoUploadService::CHUNK_ROOT) as $userDir) {
            foreach ($disk->directories($userDir) as $uploadDir) {
                $newest = 0;
                foreach ($disk->files($uploadDir) as $file) {
                    $newest = max($newest, $disk->lastModified($file));
                }

                if ($newest < $horizon) {
                    $stale[] = $uploadDir;
                }
            }
        }

        return $stale;
    }

    /**
     * @return \Illuminate\Support\Collection<int, CourseVideo>
     */
    private function unusedVideos(int $hours)
    {
        return CourseVideo::query()
            ->where('created_at', '<', now()->subHours($hours))
            ->whereNotIn('id', CourseLesson::withTrashed()->whereNotNull('video_id')->select('video_id'))
            ->get();
    }

    /**
     * Files under VIDEO_ROOT (never the chunk folder inside it) that no
     * course_videos row names.
     *
     * @return array<int, string>
     */
    private function orphanVideoFiles(string $diskName, int $horizon): array
    {
        $disk = Storage::disk($diskName);
        $known = CourseVideo::query()->pluck('path')->flip();
        $chunkPrefix = CourseVideoUploadService::CHUNK_ROOT.'/';

        $orphans = [];
        foreach ($disk->allFiles(CourseVideoUploadService::VIDEO_ROOT) as $path) {
            if (str_starts_with($path, $chunkPrefix) || $known->has($path)) {
                continue;
            }

            if ($disk->lastModified($path) < $horizon) {
                $orphans[] = $path;
            }
        }

        return $orphans;
    }
}
