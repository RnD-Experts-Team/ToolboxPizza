<?php

namespace Tests\Feature\Courses;

use App\Models\CourseVideo;
use App\Services\Courses\CourseVideoStreamService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The signed stream: no bearer token, a time-limited signature, and Range
 * support so the player can start, resume and seek back without downloading
 * the whole file.
 */
class CourseVideoStreamTest extends TestCase
{
    use RefreshDatabase;

    private const BYTES = '0123456789';

    private CourseVideo $video;

    private CourseVideoStreamService $streams;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::disk('local')->put('course-videos/2026/11/sample.mp4', self::BYTES);

        $this->video = CourseVideo::query()->create([
            'path' => 'course-videos/2026/11/sample.mp4',
            'file_name' => 'sample.mp4',
            'mime_type' => 'video/mp4',
            'size_bytes' => strlen(self::BYTES),
            'duration_seconds' => 10,
        ]);

        $this->streams = app(CourseVideoStreamService::class);
    }

    private function url(): string
    {
        return $this->streams->url($this->video, 42);
    }

    public function test_the_whole_file_plays_without_a_bearer_token(): void
    {
        $response = $this->get($this->url());

        $response->assertOk()
            ->assertHeader('Content-Type', 'video/mp4')
            ->assertHeader('Accept-Ranges', 'bytes')
            ->assertHeader('Content-Length', '10');
        $this->assertSame(self::BYTES, $response->streamedContent());
    }

    public function test_a_range_answers_206_with_just_those_bytes(): void
    {
        $response = $this->get($this->url(), ['Range' => 'bytes=2-5']);

        $response->assertStatus(206)
            ->assertHeader('Content-Range', 'bytes 2-5/10')
            ->assertHeader('Content-Length', '4');
        $this->assertSame('2345', $response->streamedContent());
    }

    public function test_an_open_ended_range_runs_to_the_end(): void
    {
        $response = $this->get($this->url(), ['Range' => 'bytes=7-']);

        $response->assertStatus(206)->assertHeader('Content-Range', 'bytes 7-9/10');
        $this->assertSame('789', $response->streamedContent());
    }

    public function test_a_suffix_range_returns_the_last_bytes(): void
    {
        // This form crashed the original new-courses trait.
        $response = $this->get($this->url(), ['Range' => 'bytes=-3']);

        $response->assertStatus(206)->assertHeader('Content-Range', 'bytes 7-9/10');
        $this->assertSame('789', $response->streamedContent());
    }

    public function test_a_range_past_the_end_is_clamped(): void
    {
        $response = $this->get($this->url(), ['Range' => 'bytes=8-500']);

        $response->assertStatus(206)->assertHeader('Content-Range', 'bytes 8-9/10');
        $this->assertSame('89', $response->streamedContent());
    }

    public function test_an_unsatisfiable_range_is_416(): void
    {
        $this->get($this->url(), ['Range' => 'bytes=20-30'])
            ->assertStatus(416)
            ->assertHeader('Content-Range', 'bytes */10');
    }

    public function test_a_tampered_link_is_refused(): void
    {
        $other = CourseVideo::query()->create([
            'path' => 'course-videos/2026/11/other.mp4', 'file_name' => 'o.mp4', 'mime_type' => 'video/mp4',
            'size_bytes' => 1, 'duration_seconds' => 1,
        ]);

        $tampered = str_replace("/course-videos/{$this->video->id}?", "/course-videos/{$other->id}?", $this->url());
        $this->get($tampered)->assertForbidden();

        $otherUser = str_replace('u=42', 'u=43', $this->url());
        $this->get($otherUser)->assertForbidden();

        $unsigned = strtok($this->url(), '?');
        $this->get($unsigned)->assertForbidden();
    }

    public function test_the_link_expires_after_the_configured_time(): void
    {
        $url = $this->url();

        $this->travel(239)->minutes();
        $this->get($url)->assertOk();

        $this->travel(2)->minutes();
        $this->get($url)->assertForbidden();
    }

    public function test_the_signature_survives_a_proxy_that_changes_the_host(): void
    {
        $path = parse_url($this->url(), PHP_URL_PATH).'?'.parse_url($this->url(), PHP_URL_QUERY);

        $this->get('https://gateway.example.com'.$path)->assertOk();
    }

    public function test_a_video_whose_file_is_gone_is_404(): void
    {
        $url = $this->url();
        Storage::disk('local')->delete($this->video->path);

        $this->get($url)->assertNotFound();
    }

    public function test_the_link_names_the_viewer_and_the_response_is_never_shared_cached(): void
    {
        $this->assertStringContainsString('u=42', $this->url());
        $this->assertStringContainsString('expires=', $this->url());

        $this->get($this->url())
            ->assertHeader('Cache-Control', 'max-age=3600, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }
}
