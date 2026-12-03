<?php

namespace Tests\Feature\Courses;

use App\Exceptions\CourseException;
use App\Services\Courses\CourseVideoUploadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsCourseWorld;
use Tests\Concerns\FakesAuthServer;
use Tests\Concerns\MakesMp4Bytes;
use Tests\TestCase;

/**
 * Chunked video upload, modelled on ScreensPizza's StationMediaUploadTest, plus
 * what this module adds: the type is sniffed, the uploader owns the chunks, and
 * a chunk over the server-safe size is refused clearly.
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

    private function sendChunk(string $uploadId, int $index, string $bytes): TestResponse
    {
        return $this->post(
            "/api/v1/course-videos/uploads/{$uploadId}/chunks/{$index}",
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

    public function test_chunks_sent_out_of_order_and_resent_assemble_byte_for_byte(): void
    {
        $uploadId = (string) Str::uuid();
        $video = $this->mp4Bytes(30_000);
        $chunks = $this->split($video, 3);

        $this->sendChunk($uploadId, 2, $chunks[2])->assertOk()
            ->assertJsonPath('data.chunk_index', 2)
            ->assertJsonPath('data.size_bytes', strlen($chunks[2]));
        $this->sendChunk($uploadId, 0, $chunks[0])->assertOk();
        $this->sendChunk($uploadId, 1, 'garbage that the retry replaces')->assertOk();
        $this->sendChunk($uploadId, 1, $chunks[1])->assertOk();

        $assembled = $this->uploads->assemble($this->trainer->id, $uploadId, 3, strlen($video));

        $this->assertSame('video/mp4', $assembled->mimeType);
        $this->assertSame(strlen($video), $assembled->sizeBytes);
        $this->assertStringStartsWith('course-videos/', $assembled->path);
        $this->assertSame($video, Storage::disk('local')->get($assembled->path));

        // The chunks stay until the caller's transaction commits...
        $dir = $this->uploads->chunkDirectory($this->trainer->id, $uploadId);
        $this->assertTrue(Storage::disk('local')->exists("{$dir}/0.part"));

        // ...then go.
        $this->uploads->discardChunks($this->trainer->id, $uploadId);
        $this->assertFalse(Storage::disk('local')->exists($dir));
    }

    public function test_chunks_are_kept_under_the_uploader_on_the_private_disk(): void
    {
        $uploadId = (string) Str::uuid();

        $this->sendChunk($uploadId, 0, 'abc')->assertOk();

        Storage::disk('local')->assertExists("course-videos/uploads/{$this->trainer->id}/{$uploadId}/0.part");
        $this->assertSame('abc', Storage::disk('local')->get("course-videos/uploads/{$this->trainer->id}/{$uploadId}/0.part"));
    }

    public function test_missing_chunks_are_listed(): void
    {
        $uploadId = (string) Str::uuid();
        $this->sendChunk($uploadId, 0, 'aa')->assertOk();
        $this->sendChunk($uploadId, 2, 'cc')->assertOk();

        try {
            $this->uploads->assemble($this->trainer->id, $uploadId, 4, 8);
            $this->fail('Expected VIDEO_UPLOAD_INCOMPLETE.');
        } catch (CourseException $e) {
            $this->assertSame('VIDEO_UPLOAD_INCOMPLETE', $e->errorCode);
            $this->assertSame(422, $e->statusCode);
            $this->assertSame([1, 3], $e->context['missing']);
        }
    }

    public function test_someone_else_cannot_finish_an_upload(): void
    {
        $uploadId = (string) Str::uuid();
        $video = $this->mp4Bytes(2000);
        $this->sendChunk($uploadId, 0, $video)->assertOk();

        $other = $this->makeUser(77, 'Other admin');

        try {
            $this->uploads->assemble($other->id, $uploadId, 1, strlen($video));
            $this->fail('Another user assembled the upload.');
        } catch (CourseException $e) {
            $this->assertSame('VIDEO_UPLOAD_INCOMPLETE', $e->errorCode);
        }
    }

    public function test_a_file_that_is_not_mp4_is_refused_and_removed(): void
    {
        $uploadId = (string) Str::uuid();
        $text = str_repeat('this is a text file, not a video. ', 50);
        $this->sendChunk($uploadId, 0, $text)->assertOk();

        try {
            $this->uploads->assemble($this->trainer->id, $uploadId, 1, strlen($text));
            $this->fail('Expected VIDEO_UPLOAD_INVALID.');
        } catch (CourseException $e) {
            $this->assertSame('VIDEO_UPLOAD_INVALID', $e->errorCode);
            $this->assertSame('not_mp4', $e->context['reason']);
        }

        $this->assertSame([], $this->assembledFiles(), 'the refused file is deleted');
    }

    public function test_a_size_that_does_not_match_is_refused_and_removed(): void
    {
        $uploadId = (string) Str::uuid();
        $video = $this->mp4Bytes(1000);
        $this->sendChunk($uploadId, 0, $video)->assertOk();

        try {
            $this->uploads->assemble($this->trainer->id, $uploadId, 1, 1001);
            $this->fail('Expected VIDEO_UPLOAD_INVALID.');
        } catch (CourseException $e) {
            $this->assertSame('size_mismatch', $e->context['reason']);
        }

        $this->assertSame([], $this->assembledFiles());
    }

    public function test_the_upload_id_must_be_a_uuid_and_the_index_a_number_in_range(): void
    {
        $this->sendChunk('not-a-uuid', 0, 'x')->assertNotFound();
        $this->sendChunk((string) Str::uuid(), CourseVideoUploadService::MAX_CHUNK_INDEX + 1, 'x')->assertNotFound();
        $this->post('/api/v1/course-videos/uploads/'.Str::uuid().'/chunks/-1', [], $this->headers())->assertNotFound();
    }

    public function test_a_chunk_is_required(): void
    {
        $this->post('/api/v1/course-videos/uploads/'.Str::uuid().'/chunks/0', [], $this->headers())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('chunk');
    }

    public function test_a_chunk_over_the_server_safe_size_is_refused_clearly(): void
    {
        config(['toolbox.courses.chunk_size_mb' => 1]);
        $this->assertSame(1024 * 1024, $this->uploads->chunkSizeBytes());

        $this->post(
            '/api/v1/course-videos/uploads/'.Str::uuid().'/chunks/0',
            ['chunk' => UploadedFile::fake()->create('0.part', 1100)],
            $this->headers(),
        )->assertUnprocessable()->assertJsonValidationErrors('chunk');

        $this->post(
            '/api/v1/course-videos/uploads/'.Str::uuid().'/chunks/0',
            ['chunk' => UploadedFile::fake()->create('0.part', 1000)],
            $this->headers(),
        )->assertOk();
    }

    public function test_the_chunk_route_needs_a_signed_in_user(): void
    {
        $this->post('/api/v1/course-videos/uploads/'.Str::uuid().'/chunks/0', [], ['Accept' => 'application/json'])
            ->assertUnauthorized();
    }

    public function test_the_chunk_route_swaps_the_general_limit_for_its_own(): void
    {
        $route = Route::getRoutes()->getByName('api.v1.course-videos.uploads.chunks.store');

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
