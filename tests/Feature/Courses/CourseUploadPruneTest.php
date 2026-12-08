<?php

namespace Tests\Feature\Courses;

use App\Models\CourseVideo;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsCourseWorld;
use Tests\TestCase;

/**
 * courses:prune-uploads. Three ways course-video bytes end up unused, each
 * removed only once it is older than the stale window - never mid-upload.
 */
class CourseUploadPruneTest extends TestCase
{
    use BuildsCourseWorld, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config(['toolbox.courses.upload_stale_hours' => 24]);

        $this->buildCourseWorld();
    }

    private function putAged(string $path, int $hoursOld, string $bytes = 'x'): void
    {
        Storage::disk('local')->put($path, $bytes);
        touch(Storage::disk('local')->path($path), now()->subHours($hoursOld)->getTimestamp());
    }

    private function videoRow(string $path, int $hoursOld): CourseVideo
    {
        $this->putAged($path, $hoursOld);

        $video = CourseVideo::query()->create([
            'path' => $path, 'file_name' => 'v.mp4', 'mime_type' => 'video/mp4',
            'size_bytes' => 1, 'duration_seconds' => 60,
        ]);
        CourseVideo::query()->whereKey($video->id)->update(['created_at' => now()->subHours($hoursOld)]);

        return $video->fresh();
    }

    public function test_a_complete_upload_no_lesson_took_goes_with_its_file_and_a_fresh_one_stays(): void
    {
        $complete = fn (string $id) => json_encode(['status' => 'complete', 'path' => "course-videos/2026/12/{$id}.mp4"]);

        // Old: meta and file both past the window.
        $this->putAged('course-videos/2026/12/old.mp4', 30);
        $this->putAged('course-videos/uploads/9001/old/meta.json', 30, $complete('old'));
        // Fresh meta, but its file a little older than the window: the file waits for its lesson.
        $this->putAged('course-videos/2026/12/fresh.mp4', 30);
        $this->putAged('course-videos/uploads/9001/fresh/meta.json', 1, $complete('fresh'));

        $this->artisan('courses:prune-uploads')->assertSuccessful();

        Storage::disk('local')->assertMissing('course-videos/uploads/9001/old');
        Storage::disk('local')->assertMissing('course-videos/2026/12/old.mp4');
        Storage::disk('local')->assertExists('course-videos/uploads/9001/fresh/meta.json');
        Storage::disk('local')->assertExists('course-videos/2026/12/fresh.mp4');
    }

    public function test_abandoned_chunk_uploads_go_and_active_ones_stay(): void
    {
        $this->putAged('course-videos/uploads/9001/old-upload/0.part', 30);
        $this->putAged('course-videos/uploads/9001/old-upload/1.part', 26);
        // One fresh chunk keeps the whole upload alive.
        $this->putAged('course-videos/uploads/9001/live-upload/0.part', 30);
        $this->putAged('course-videos/uploads/9001/live-upload/1.part', 1);

        $this->artisan('courses:prune-uploads')->assertSuccessful();

        Storage::disk('local')->assertMissing('course-videos/uploads/9001/old-upload');
        Storage::disk('local')->assertExists('course-videos/uploads/9001/live-upload/0.part');
    }

    public function test_videos_no_lesson_uses_go_but_a_removed_lessons_video_stays(): void
    {
        $course = $this->makeCourse();

        $unused = $this->videoRow('course-videos/2026/11/unused.mp4', 30);
        $fresh = $this->videoRow('course-videos/2026/11/fresh.mp4', 2);

        $live = $this->addVideoLesson($course);
        $removed = $this->addVideoLesson($course);
        $removed->delete();
        foreach ([$live->video, $removed->video] as $video) {
            $this->putAged($video->path, 30);
            CourseVideo::query()->whereKey($video->id)->update(['created_at' => now()->subHours(30)]);
        }

        $this->artisan('courses:prune-uploads')->assertSuccessful();

        $this->assertModelMissing($unused);
        Storage::disk('local')->assertMissing($unused->path);

        $this->assertModelExists($fresh);
        $this->assertModelExists($live->video);
        Storage::disk('local')->assertExists($live->video->path);
        // The removed lesson's history still needs its video.
        $this->assertModelExists($removed->video);
        Storage::disk('local')->assertExists($removed->video->path);
    }

    public function test_old_files_with_no_row_go_but_never_the_chunk_folder(): void
    {
        $known = $this->videoRow('course-videos/2026/11/known.mp4', 30);
        $this->addVideoLesson($this->makeCourse())->update(['video_id' => $known->id]);

        $this->putAged('course-videos/2026/11/orphan.mp4', 30);
        $this->putAged('course-videos/2026/11/assembling-now.mp4', 1);
        $this->putAged('course-videos/uploads/9001/live/0.part', 1);

        $this->artisan('courses:prune-uploads')->assertSuccessful();

        Storage::disk('local')->assertMissing('course-videos/2026/11/orphan.mp4');
        Storage::disk('local')->assertExists('course-videos/2026/11/assembling-now.mp4');
        Storage::disk('local')->assertExists('course-videos/2026/11/known.mp4');
        Storage::disk('local')->assertExists('course-videos/uploads/9001/live/0.part');
    }

    public function test_a_dry_run_reports_and_deletes_nothing(): void
    {
        $this->putAged('course-videos/uploads/9001/old/0.part', 30);
        $unused = $this->videoRow('course-videos/2026/11/unused.mp4', 30);
        $this->putAged('course-videos/2026/11/orphan.mp4', 30);

        $this->artisan('courses:prune-uploads --dry-run')
            ->expectsOutputToContain('abandoned chunk uploads: 1')
            ->expectsOutputToContain('videos no lesson uses:   1')
            ->expectsOutputToContain('video files with no row: 1')
            ->assertSuccessful();

        Storage::disk('local')->assertExists('course-videos/uploads/9001/old/0.part');
        Storage::disk('local')->assertExists('course-videos/2026/11/orphan.mp4');
        $this->assertModelExists($unused);
    }

    public function test_a_window_under_one_hour_is_refused(): void
    {
        $this->artisan('courses:prune-uploads --hours=0')->assertFailed();
    }

    public function test_it_is_scheduled_daily(): void
    {
        $commands = collect(app(Schedule::class)->events())->map(fn ($e) => $e->command.' @ '.$e->expression);

        $this->assertTrue(
            $commands->contains(fn ($c) => str_contains($c, 'courses:prune-uploads') && str_ends_with($c, '30 7 * * *')),
            'courses:prune-uploads at 07:30 daily',
        );
    }
}
