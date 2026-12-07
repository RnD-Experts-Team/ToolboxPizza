<?php

namespace Tests\Feature\Courses;

use App\Services\Courses\CourseVideoUploadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsCourseWorld;
use Tests\Concerns\FakesAuthServer;
use Tests\Concerns\MakesMp4Bytes;
use Tests\TestCase;

/**
 * Chunked video upload, the NotificationsPizza way: the server opens the
 * upload and issues its uuid, chunks answer 202 until the last one assembles
 * the file (201), and DELETE cancels. On top of that: the type is sniffed, the
 * upload belongs to whoever started it, and the chunk size fits the server.
 */
class CourseVideoUploadTest extends TestCase
{
    use BuildsCourseWorld, FakesAuthServer, MakesMp4Bytes, RefreshDatabase;

    private CourseVideoUploadService $uploads;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $this->buildCourseWorld();
        $this->fakeAuthServer($this->trainer);
        $this->uploads = app(CourseVideoUploadService::class);
    }

    private function start(int $size, int $chunks = 1, array $extra = []): TestResponse
    {
        return $this->postJson('/api/v1/media/video/uploads', $extra + [
            'total_chunks' => $chunks,
            'total_size' => $size,
            'file_name' => 'dough.mp4',
            'duration_seconds' => 120,
            'width' => 1280,
            'height' => 720,
        ], $this->headers());
    }

    private function startedUuid(int $size, int $chunks = 1): string
    {
        return $this->start($size, $chunks)->assertCreated()->json('data.upload_uuid');
    }

    private function sendChunk(string $uuid, int $index, string $bytes): TestResponse
    {
        return $this->post(
            "/api/v1/media/video/uploads/{$uuid}/chunks/{$index}",
            ['chunk' => UploadedFile::fake()->createWithContent("{$index}.part", $bytes)],
            $this->headers(),
        );
    }

    /**
     * @return array<int, string>
     */
    private function split(string $bytes, int $parts): array
    {
        return str_split($bytes, (int) ceil(strlen($bytes) / $parts));
    }

    /**
     * @return array<string, mixed>
     */
    private function meta(string $uuid, ?int $userId = null): array
    {
        $dir = $this->uploads->chunkDirectory($userId ?? $this->trainer->id, $uuid);

        return json_decode(Storage::disk('local')->get("{$dir}/meta.json"), true);
    }

    // ── Start ──────────────────────────────────────────────────────────────

    public function test_start_issues_a_server_uuid_and_the_chunk_size(): void
    {
        $response = $this->start(30_000, 3)->assertCreated()
            ->assertJsonPath('data.total_chunks', 3)
            ->assertJsonPath('data.chunk_size_bytes', $this->uploads->chunkSizeBytes())
            ->assertJsonPath('data.min_chunk_bytes', CourseVideoUploadService::MIN_CHUNK_BYTES);

        $uuid = $response->json('data.upload_uuid');
        $this->assertTrue(Str::isUuid($uuid));

        $meta = $this->meta($uuid);
        $this->assertSame('uploading', $meta['status']);
        $this->assertSame(30_000, $meta['total_size']);
        $this->assertSame('dough.mp4', $meta['file_name']);
        $this->assertSame(120, $meta['duration_seconds']);
    }

    public function test_start_validates_what_it_is_told(): void
    {
        $this->postJson('/api/v1/media/video/uploads', [], $this->headers())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['total_chunks', 'total_size', 'file_name', 'duration_seconds']);

        $this->start(1000, 1, ['file_name' => 'dough.mov'])
            ->assertUnprocessable()->assertJsonValidationErrors('file_name');

        $this->start(1000, 1, ['duration_seconds' => 21601])
            ->assertUnprocessable()->assertJsonValidationErrors('duration_seconds');

        $this->start(1000, CourseVideoUploadService::MAX_CHUNKS + 1)
            ->assertUnprocessable()->assertJsonValidationErrors('total_chunks');
    }

    public function test_chunks_that_cannot_hold_the_size_are_refused_at_start(): void
    {
        config(['toolbox.courses.chunk_size_mb' => 1]);

        $this->start(3 * 1024 * 1024, 2)
            ->assertUnprocessable()->assertJsonValidationErrors('total_chunks');
        $this->start(3 * 1024 * 1024, 3)->assertCreated();
    }

    // ── Chunks ─────────────────────────────────────────────────────────────

    public function test_chunks_out_of_order_and_resent_assemble_byte_for_byte_on_the_last_one(): void
    {
        $video = $this->mp4Bytes(30_000);
        $chunks = $this->split($video, 3);
        $uuid = $this->startedUuid(strlen($video), 3);

        $this->sendChunk($uuid, 2, $chunks[2])->assertStatus(202)
            ->assertJsonPath('data.upload_uuid', $uuid)
            ->assertJsonPath('data.chunk_index', 2)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.received', 1)
            ->assertJsonPath('data.total', 3);
        $this->sendChunk($uuid, 1, str_repeat('x', 10))->assertStatus(202);
        $this->sendChunk($uuid, 1, $chunks[1])->assertStatus(202)->assertJsonPath('data.received', 2);

        // The last missing chunk assembles the file.
        $this->sendChunk($uuid, 0, $chunks[0])->assertCreated()
            ->assertJsonPath('data.status', 'complete')
            ->assertJsonPath('data.received', 3);

        [$file] = $this->uploads->completed($this->trainer->id, $uuid);
        $this->assertSame('video/mp4', $file->mimeType);
        $this->assertSame(strlen($video), $file->sizeBytes);
        $this->assertStringStartsWith('course-videos/', $file->path);
        $this->assertSame($video, Storage::disk('local')->get($file->path));

        // The parts are gone; meta.json waits for a lesson to take the file.
        $dir = $this->uploads->chunkDirectory($this->trainer->id, $uuid);
        Storage::disk('local')->assertMissing("{$dir}/0.part");
        $this->assertSame('complete', $this->meta($uuid)['status']);

        // A chunk resent after completion changes nothing.
        $this->sendChunk($uuid, 0, $chunks[0])->assertCreated()->assertJsonPath('data.status', 'complete');
    }

    public function test_chunks_are_kept_under_the_uploader_on_the_private_disk(): void
    {
        $uuid = $this->startedUuid(10, 2);

        $this->sendChunk($uuid, 0, 'abc')->assertStatus(202);

        Storage::disk('local')->assertExists("course-videos/uploads/{$this->trainer->id}/{$uuid}/0.part");
        $this->assertSame('abc', Storage::disk('local')->get("course-videos/uploads/{$this->trainer->id}/{$uuid}/0.part"));
    }

    public function test_an_upload_that_was_never_started_or_is_someone_elses_is_not_found(): void
    {
        $this->sendChunk((string) Str::uuid(), 0, 'x')
            ->assertNotFound()->assertJsonPath('error.code', 'VIDEO_UPLOAD_NOT_FOUND');

        // Another admin's upload: the same answer, and nothing is written to it.
        $other = $this->makeUser(77, 'Other admin');
        $theirs = $this->uploads->start($other->id, 2, 10, 'x.mp4', 10, null, null)['upload_uuid'];

        $this->sendChunk($theirs, 0, 'abc')
            ->assertNotFound()->assertJsonPath('error.code', 'VIDEO_UPLOAD_NOT_FOUND');
        Storage::disk('local')->assertMissing($this->uploads->chunkDirectory($other->id, $theirs).'/0.part');

        // ...and cancelling it here leaves it alone.
        $this->deleteJson("/api/v1/media/video/uploads/{$theirs}", [], $this->headers())->assertOk();
        $this->assertSame('uploading', $this->meta($theirs, $other->id)['status']);
    }

    public function test_an_index_past_the_declared_chunks_is_refused(): void
    {
        $uuid = $this->startedUuid(10, 2);

        $this->sendChunk($uuid, 2, 'x')->assertUnprocessable()->assertJsonValidationErrors('chunk_index');
    }

    public function test_more_bytes_than_declared_end_the_upload(): void
    {
        $uuid = $this->startedUuid(10, 2);

        $this->sendChunk($uuid, 0, str_repeat('a', 11))
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VIDEO_UPLOAD_INVALID')
            ->assertJsonPath('error.reason', 'size_mismatch');

        Storage::disk('local')->assertMissing($this->uploads->chunkDirectory($this->trainer->id, $uuid));
    }

    public function test_fewer_bytes_than_declared_are_refused_when_assembling(): void
    {
        $video = $this->mp4Bytes(1000);
        $uuid = $this->startedUuid(1001, 1);

        $this->sendChunk($uuid, 0, $video)
            ->assertUnprocessable()->assertJsonPath('error.reason', 'size_mismatch');

        $this->assertSame([], $this->assembledFiles());
        Storage::disk('local')->assertMissing($this->uploads->chunkDirectory($this->trainer->id, $uuid));
    }

    public function test_a_file_that_is_not_mp4_is_refused_and_removed(): void
    {
        $text = str_repeat('this is a text file, not a video. ', 50);
        $uuid = $this->startedUuid(strlen($text), 1);

        $this->sendChunk($uuid, 0, $text)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VIDEO_UPLOAD_INVALID')
            ->assertJsonPath('error.reason', 'not_mp4');

        $this->assertSame([], $this->assembledFiles(), 'the refused file is deleted');
        Storage::disk('local')->assertMissing($this->uploads->chunkDirectory($this->trainer->id, $uuid));
    }

    public function test_the_uuid_must_be_a_uuid_and_the_index_a_number(): void
    {
        $this->sendChunk('not-a-uuid', 0, 'x')->assertNotFound();
        $this->post('/api/v1/media/video/uploads/'.Str::uuid().'/chunks/-1', [], $this->headers())->assertNotFound();
        $this->deleteJson('/api/v1/media/video/uploads/not-a-uuid', [], $this->headers())->assertNotFound();
    }

    public function test_a_chunk_is_required(): void
    {
        $uuid = $this->startedUuid(10, 1);

        $this->post("/api/v1/media/video/uploads/{$uuid}/chunks/0", [], $this->headers())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('chunk');
    }

    public function test_a_chunk_over_the_server_safe_size_is_refused_clearly(): void
    {
        config(['toolbox.courses.chunk_size_mb' => 1]);
        $this->assertSame(1024 * 1024, $this->uploads->chunkSizeBytes());
        $uuid = $this->startedUuid(3 * 1024 * 1024, 3);

        $this->post(
            "/api/v1/media/video/uploads/{$uuid}/chunks/0",
            ['chunk' => UploadedFile::fake()->create('0.part', 1100)],
            $this->headers(),
        )->assertUnprocessable()->assertJsonValidationErrors('chunk');

        $this->post(
            "/api/v1/media/video/uploads/{$uuid}/chunks/0",
            ['chunk' => UploadedFile::fake()->create('0.part', 1000)],
            $this->headers(),
        )->assertStatus(202);
    }

    // ── Cancel ─────────────────────────────────────────────────────────────

    public function test_cancel_deletes_the_chunks_and_an_unused_file(): void
    {
        $pending = $this->startedUuid(10, 2);
        $this->sendChunk($pending, 0, 'abc')->assertStatus(202);

        $this->deleteJson("/api/v1/media/video/uploads/{$pending}", [], $this->headers())
            ->assertOk()
            ->assertJsonPath('data.upload_uuid', $pending)
            ->assertJsonPath('data.status', 'cancelled');
        Storage::disk('local')->assertMissing($this->uploads->chunkDirectory($this->trainer->id, $pending));

        // A complete upload no lesson took: its assembled file goes too.
        $complete = $this->completedUpload($this->trainer->id);
        $this->assertCount(1, $this->assembledFiles());

        $this->deleteJson("/api/v1/media/video/uploads/{$complete}", [], $this->headers())->assertOk();
        $this->assertSame([], $this->assembledFiles());

        // Cancelling again, or an unknown upload, is fine.
        $this->deleteJson("/api/v1/media/video/uploads/{$complete}", [], $this->headers())->assertOk();
        $this->sendChunk($complete, 0, 'x')->assertNotFound();
    }

    // ── Routes ─────────────────────────────────────────────────────────────

    public function test_the_upload_routes_need_a_signed_in_user(): void
    {
        $json = ['Accept' => 'application/json'];

        $this->post('/api/v1/media/video/uploads', [], $json)->assertUnauthorized();
        $this->post('/api/v1/media/video/uploads/'.Str::uuid().'/chunks/0', [], $json)->assertUnauthorized();
        $this->delete('/api/v1/media/video/uploads/'.Str::uuid(), [], $json)->assertUnauthorized();
    }

    public function test_the_chunk_route_swaps_the_general_limit_for_its_own(): void
    {
        $route = Route::getRoutes()->getByName('api.v1.media.video.uploads.chunks.store');

        $this->assertContains('throttle:api-upload-chunk', $route->gatherMiddleware());
        $this->assertContains('auth.token.store', $route->gatherMiddleware());
        // gatherMiddleware() still lists the group's entries; the exclusion is separate.
        $this->assertContains('throttle:api', $route->excludedMiddleware());
    }

    /**
     * Assembled videos on the video disk - the chunk folder excluded.
     *
     * @return array<int, string>
     */
    private function assembledFiles(): array
    {
        return array_values(array_filter(
            Storage::disk('local')->allFiles('course-videos'),
            fn (string $p) => ! str_starts_with($p, CourseVideoUploadService::CHUNK_ROOT.'/'),
        ));
    }
}
