<?php

namespace App\Services\Courses;

use App\Exceptions\CourseException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use finfo;

/**
 * Chunked video upload, the ScreensPizza way (StationMediaController), with
 * the changes the design calls for:
 *
 *  - the browser makes the upload id (crypto.randomUUID()), so there is no
 *    "init" request;
 *  - chunks live under the uploader's user id, so nobody can finish someone
 *    else's upload;
 *  - "complete" is not a route: lesson creation calls assemble();
 *  - the final file goes on the PRIVATE video disk, and its type is sniffed
 *    with finfo instead of trusting what the browser said;
 *  - the chunk size adapts to the server's live PHP limits (chunkSizeBytes),
 *    so no php.ini change is needed to deploy.
 *
 * Chunks always go on the `local` disk; the assembled video on
 * config('toolbox.courses.video_disk'). Both must be local-driver disks: the
 * assembly streams through real file paths.
 */
class CourseVideoUploadService
{
    /** Where chunks wait, on the local disk: {CHUNK_ROOT}/{userId}/{uploadId}/{index}.part */
    public const CHUNK_ROOT = 'course-videos/uploads';

    /** Where assembled videos go, on the video disk: {VIDEO_ROOT}/{Y}/{m}/{uuid}.mp4 */
    public const VIDEO_ROOT = 'course-videos';

    /** MP4 only, by decision. Checked against the sniffed type. */
    public const ALLOWED_MIME = 'video/mp4';

    /** Highest chunk index accepted - 100 000 chunks of 256 KB is ~24 GB. */
    public const MAX_CHUNK_INDEX = 99_999;

    /** The frontend never halves below this after an nginx 413. */
    public const MIN_CHUNK_BYTES = 256 * 1024;

    /** Room left in post_max_size for the multipart envelope around the chunk. */
    private const MULTIPART_OVERHEAD_BYTES = 64 * 1024;

    private const CHUNK_DISK = 'local';

    // ── Chunk size ─────────────────────────────────────────────────────────

    /**
     * The chunk size the frontend must use: what config asks for, lowered to
     * fit THIS server's PHP limits. Sent to the frontend; chunk validation uses
     * the same number, so the two can never disagree.
     */
    public function chunkSizeBytes(): int
    {
        return self::fitChunkSize(
            (int) config('toolbox.courses.chunk_size_mb') * 1024 * 1024,
            (string) ini_get('upload_max_filesize'),
            (string) ini_get('post_max_size'),
        );
    }

    /**
     * Pure arithmetic, so it is testable with any php.ini values.
     *
     *   min(wanted, upload_max_filesize, post_max_size − 64 KB)
     *
     * A limit of 0 or less means "no limit" (that is what PHP means by it).
     * Never returns less than 64 KB, which no real server is configured below.
     */
    public static function fitChunkSize(int $wantedBytes, string $uploadMaxFilesize, string $postMaxSize): int
    {
        $size = max($wantedBytes, 1);

        $uploadMax = self::iniBytes($uploadMaxFilesize);
        if ($uploadMax > 0) {
            $size = min($size, $uploadMax);
        }

        $postMax = self::iniBytes($postMaxSize);
        if ($postMax > 0) {
            $size = min($size, $postMax - self::MULTIPART_OVERHEAD_BYTES);
        }

        return max($size, 64 * 1024);
    }

    /**
     * php.ini shorthand to bytes: "2M" → 2097152, "512K", "1G", "8388608".
     * Empty or "-1" → -1 (no limit).
     */
    public static function iniBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') {
            return -1;
        }

        $number = (int) $value;
        $unit = strtolower(substr($value, -1));

        return match ($unit) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }

    // ── Chunks ─────────────────────────────────────────────────────────────

    public function chunkDirectory(int $userId, string $uploadId): string
    {
        return self::CHUNK_ROOT.'/'.$userId.'/'.$uploadId;
    }

    /**
     * Saves one chunk. Any order; sending the same index again replaces it,
     * which is how the frontend retries a failed chunk.
     *
     * @return int the stored chunk's size in bytes
     */
    public function storeChunk(int $userId, string $uploadId, int $index, UploadedFile $chunk): int
    {
        Storage::disk(self::CHUNK_DISK)->putFileAs(
            $this->chunkDirectory($userId, $uploadId),
            $chunk,
            $index.'.part',
        );

        return (int) $chunk->getSize();
    }

    /**
     * Indexes 0..totalChunks-1 that have not arrived.
     *
     * @return array<int, int>
     */
    public function missingChunks(int $userId, string $uploadId, int $totalChunks): array
    {
        $disk = Storage::disk(self::CHUNK_DISK);
        $dir = $this->chunkDirectory($userId, $uploadId);

        $missing = [];
        for ($i = 0; $i < $totalChunks; $i++) {
            if (! $disk->exists("{$dir}/{$i}.part")) {
                $missing[] = $i;
            }
        }

        return $missing;
    }

    // ── Assembly ───────────────────────────────────────────────────────────

    /**
     * Joins the chunks into one file on the video disk and verifies it.
     * Streams chunk by chunk (stream_copy_to_stream), never holding the video
     * in memory. The chunks are left in place: the caller discards them once
     * its own transaction has committed.
     *
     * @throws CourseException VIDEO_UPLOAD_INCOMPLETE (missing[]) or
     *                         VIDEO_UPLOAD_INVALID (size_mismatch | not_mp4)
     */
    public function assemble(int $userId, string $uploadId, int $totalChunks, int $totalSize): AssembledVideo
    {
        $missing = $this->missingChunks($userId, $uploadId, $totalChunks);
        if ($missing !== []) {
            // Capped: a 10 000-chunk upload that never started needs no 10 000-item reply.
            throw CourseException::videoUploadIncomplete(array_slice($missing, 0, 500));
        }

        // A 2 GB join takes seconds to tens of seconds on disk.
        @set_time_limit(0);

        $videoDisk = Storage::disk($this->videoDisk());
        $path = self::VIDEO_ROOT.'/'.now('UTC')->format('Y/m').'/'.Str::uuid().'.mp4';
        $fullPath = $videoDisk->path($path);

        if (! is_dir(dirname($fullPath)) && ! mkdir(dirname($fullPath), 0755, true) && ! is_dir(dirname($fullPath))) {
            throw new RuntimeException('Unable to create the video directory.');
        }

        $output = fopen($fullPath, 'xb');
        if ($output === false) {
            throw new RuntimeException('Unable to create the video file.');
        }

        $chunkDisk = Storage::disk(self::CHUNK_DISK);
        $dir = $this->chunkDirectory($userId, $uploadId);

        try {
            for ($i = 0; $i < $totalChunks; $i++) {
                $input = fopen($chunkDisk->path("{$dir}/{$i}.part"), 'rb');
                if ($input === false) {
                    throw new RuntimeException("Unable to read chunk {$i}.");
                }

                try {
                    stream_copy_to_stream($input, $output);
                } finally {
                    fclose($input);
                }
            }
        } catch (\Throwable $e) {
            fclose($output);
            @unlink($fullPath);

            throw $e;
        }

        fclose($output);
        clearstatcache(true, $fullPath);

        // Size first: cheap, and a short file is the usual failure (a chunk
        // that was cut off or sent twice with different bytes).
        $size = (int) filesize($fullPath);
        if ($size !== $totalSize) {
            @unlink($fullPath);

            throw CourseException::videoUploadInvalid('size_mismatch');
        }

        $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($fullPath);
        if ($mime !== self::ALLOWED_MIME) {
            @unlink($fullPath);

            throw CourseException::videoUploadInvalid('not_mp4');
        }

        return new AssembledVideo($path, $mime, $size);
    }

    /** After the lesson committed: the chunks have done their job. */
    public function discardChunks(int $userId, string $uploadId): void
    {
        Storage::disk(self::CHUNK_DISK)->deleteDirectory($this->chunkDirectory($userId, $uploadId));
    }

    /** The lesson transaction failed: drop the file, keep the chunks for a retry. */
    public function discardAssembled(AssembledVideo $video): void
    {
        Storage::disk($this->videoDisk())->delete($video->path);
    }

    public function videoDisk(): string
    {
        return (string) config('toolbox.courses.video_disk');
    }
}
