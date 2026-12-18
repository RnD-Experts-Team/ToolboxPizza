<?php

namespace App\Services\Courses;

use App\Exceptions\CourseException;
use finfo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Chunked video upload, the NotificationsPizza way
 * (AnnouncementVideoChunkUploadService), as the manager asked:
 *
 *   POST   media/video/uploads                          start: the SERVER issues the upload uuid
 *   POST   media/video/uploads/{uuid}/chunks/{index}    a chunk; the last one assembles the file
 *   DELETE media/video/uploads/{uuid}                    cancel: chunks (and an unused file) deleted
 *
 * The upload's state lives in a meta.json next to its chunks. When the last
 * chunk arrives the file is assembled and checked, and the upload is
 * "complete": creating a video lesson then only names the upload uuid.
 *
 * Kept from the courses design, on top of NotificationsPizza's:
 *  - the file goes on the PRIVATE video disk (played through signed links);
 *  - its type is sniffed with finfo - it must really be an MP4;
 *  - the upload belongs to the user who started it (their id is in the path),
 *    so nobody else can send chunks to it, use it or cancel it;
 *  - the chunk size fits this server's PHP limits (chunkSizeBytes);
 *  - abandoned uploads are removed by courses:prune-uploads.
 *
 * Chunks and meta.json go on the `local` disk; the assembled video on
 * config('toolbox.courses.video_disk'). Both must be local-driver disks.
 */
class CourseVideoUploadService
{
    /** {CHUNK_ROOT}/{userId}/{uuid}/meta.json and {index}.part, on the local disk */
    public const CHUNK_ROOT = 'course-videos/uploads';

    /** Where assembled videos go, on the video disk: {VIDEO_ROOT}/{Y}/{m}/{uuid}.mp4 */
    public const VIDEO_ROOT = 'course-videos';

    /** MP4 only, by decision. Checked against the sniffed type. */
    public const ALLOWED_MIME = 'video/mp4';

    /** Most chunks one upload may have - 100 000 chunks of 256 KB is ~24 GB. */
    public const MAX_CHUNKS = 100_000;

    /** The frontend never halves below this after an nginx 413. */
    public const MIN_CHUNK_BYTES = 256 * 1024;

    /** Room left in post_max_size for the multipart envelope around the chunk. */
    private const MULTIPART_OVERHEAD_BYTES = 64 * 1024;

    private const CHUNK_DISK = 'local';

    public const UPLOADING = 'uploading';

    public const COMPLETE = 'complete';

    // ── Chunk size ─────────────────────────────────────────────────────────

    /**
     * The chunk size the frontend must use: what config asks for, lowered to
     * fit THIS server's PHP limits. Returned by start(); chunk validation uses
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

    // ── Start ──────────────────────────────────────────────────────────────

    /**
     * Opens an upload and hands back its uuid - the frontend never makes one.
     * What the admin's browser read from the file (duration, size in pixels)
     * travels here once, and is used when the lesson is created.
     *
     * @return array{upload_uuid: string, total_chunks: int, chunk_size_bytes: int, min_chunk_bytes: int}
     */
    public function start(int $userId, int $totalChunks, int $totalSize, string $fileName, int $durationSeconds, ?int $width, ?int $height): array
    {
        $chunkSize = $this->chunkSizeBytes();

        // The declared chunks must be able to hold the declared size.
        if ($totalChunks * $chunkSize < $totalSize) {
            throw ValidationException::withMessages([
                'total_chunks' => "{$totalChunks} chunks of at most {$chunkSize} bytes cannot hold {$totalSize} bytes.",
            ]);
        }

        $uuid = (string) Str::uuid();

        $this->writeMeta($userId, $uuid, [
            'status' => self::UPLOADING,
            'total_chunks' => $totalChunks,
            'total_size' => $totalSize,
            'file_name' => $fileName,
            'duration_seconds' => $durationSeconds,
            'width' => $width,
            'height' => $height,
        ]);

        return [
            'upload_uuid' => $uuid,
            'total_chunks' => $totalChunks,
            'chunk_size_bytes' => $chunkSize,
            'min_chunk_bytes' => self::MIN_CHUNK_BYTES,
        ];
    }

    // ── Chunks ─────────────────────────────────────────────────────────────

    /**
     * Saves one chunk. Any order; sending the same index again replaces it.
     * The chunk that completes the set assembles the file and answers
     * `complete`; every other one answers `pending`.
     *
     * @return array{status: string, received: int, total: int}
     */
    public function storeChunk(int $userId, string $uuid, int $index, UploadedFile $chunk): array
    {
        $meta = $this->meta($userId, $uuid);
        $total = (int) $meta['total_chunks'];

        if ($meta['status'] === self::COMPLETE) {
            return ['status' => self::COMPLETE, 'received' => $total, 'total' => $total];
        }

        if ($index >= $total) {
            throw ValidationException::withMessages([
                'chunk_index' => "This upload has {$total} chunks (0 to ".($total - 1).').',
            ]);
        }

        $disk = Storage::disk(self::CHUNK_DISK);
        $dir = $this->chunkDirectory($userId, $uuid);
        $disk->putFileAs($dir, $chunk, $index.'.part');

        // Stopped early when more bytes arrive than were declared.
        $parts = $this->partFiles($userId, $uuid);
        $received = array_sum(array_map(fn (string $p) => $disk->size($p), $parts));
        if ($received > (int) $meta['total_size']) {
            $disk->deleteDirectory($dir);

            throw CourseException::videoUploadInvalid('size_mismatch');
        }

        if (count($parts) < $total) {
            return ['status' => 'pending', 'received' => count($parts), 'total' => $total];
        }

        return $this->finish($userId, $uuid, $total);
    }

    /**
     * Assembles once all chunks are in. Two last chunks arriving at the same
     * moment both get here: the lock lets one assemble while the other waits,
     * then finds the upload complete.
     *
     * @return array{status: string, received: int, total: int}
     */
    private function finish(int $userId, string $uuid, int $total): array
    {
        return Cache::lock("course-upload-finish:{$userId}:{$uuid}", 1800)->block(600, function () use ($userId, $uuid, $total) {
            $meta = $this->meta($userId, $uuid);
            if ($meta['status'] === self::COMPLETE) {
                return ['status' => self::COMPLETE, 'received' => $total, 'total' => $total];
            }

            try {
                $file = $this->assemble($userId, $uuid, $total, (int) $meta['total_size']);
            } catch (CourseException $e) {
                // A file that is not an MP4, or of the wrong size, ends the upload.
                Storage::disk(self::CHUNK_DISK)->deleteDirectory($this->chunkDirectory($userId, $uuid));

                throw $e;
            }

            $this->writeMeta($userId, $uuid, [
                ...$meta,
                'status' => self::COMPLETE,
                'path' => $file->path,
                'mime_type' => $file->mimeType,
                'size_bytes' => $file->sizeBytes,
            ]);

            // The parts have done their job; meta.json stays until a lesson
            // takes the file (or the upload is cancelled / pruned).
            foreach ($this->partFiles($userId, $uuid) as $part) {
                Storage::disk(self::CHUNK_DISK)->delete($part);
            }

            return ['status' => self::COMPLETE, 'received' => $total, 'total' => $total];
        });
    }

    /**
     * Joins the chunks into one file on the video disk and verifies it.
     * Streams chunk by chunk, never holding the video in memory.
     *
     * @throws CourseException VIDEO_UPLOAD_INCOMPLETE or VIDEO_UPLOAD_INVALID
     */
    private function assemble(int $userId, string $uuid, int $totalChunks, int $totalSize): AssembledVideo
    {
        $missing = $this->missingChunks($userId, $uuid, $totalChunks);
        if ($missing !== []) {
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
        $dir = $this->chunkDirectory($userId, $uuid);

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

    // ── Using and cancelling ───────────────────────────────────────────────

    /**
     * A COMPLETE upload of this user, ready to become a lesson's video.
     *
     * @return array{0: AssembledVideo, 1: array<string, mixed>} [the file, its meta]
     *
     * @throws CourseException VIDEO_UPLOAD_NOT_FOUND or VIDEO_UPLOAD_INCOMPLETE
     */
    public function completed(int $userId, string $uuid): array
    {
        $meta = $this->meta($userId, $uuid);

        if ($meta['status'] !== self::COMPLETE) {
            throw CourseException::videoUploadIncomplete(
                array_slice($this->missingChunks($userId, $uuid, (int) $meta['total_chunks']), 0, 500),
            );
        }

        return [new AssembledVideo((string) $meta['path'], (string) $meta['mime_type'], (int) $meta['size_bytes']), $meta];
    }

    /** After a lesson took the file: the upload record has done its job. */
    public function release(int $userId, string $uuid): void
    {
        Storage::disk(self::CHUNK_DISK)->deleteDirectory($this->chunkDirectory($userId, $uuid));
    }

    /**
     * The admin gave up: chunks, meta and an assembled file no lesson took are
     * deleted. Always succeeds - cancelling twice, or an unknown upload, is fine.
     */
    public function cancel(int $userId, string $uuid): void
    {
        $meta = $this->readMeta($userId, $uuid);

        if ($meta !== null && $meta['status'] === self::COMPLETE && ! empty($meta['path'])) {
            Storage::disk($this->videoDisk())->delete((string) $meta['path']);
        }

        Storage::disk(self::CHUNK_DISK)->deleteDirectory($this->chunkDirectory($userId, $uuid));
    }

    // ── Internals ──────────────────────────────────────────────────────────

    public function chunkDirectory(int $userId, string $uuid): string
    {
        return self::CHUNK_ROOT.'/'.$userId.'/'.strtolower($uuid);
    }

    /**
     * Indexes 0..totalChunks-1 that have not arrived.
     *
     * @return array<int, int>
     */
    public function missingChunks(int $userId, string $uuid, int $totalChunks): array
    {
        $disk = Storage::disk(self::CHUNK_DISK);
        $dir = $this->chunkDirectory($userId, $uuid);

        $missing = [];
        for ($i = 0; $i < $totalChunks; $i++) {
            if (! $disk->exists("{$dir}/{$i}.part")) {
                $missing[] = $i;
            }
        }

        return $missing;
    }

    /**
     * @return array<int, string>
     */
    private function partFiles(int $userId, string $uuid): array
    {
        return array_values(array_filter(
            Storage::disk(self::CHUNK_DISK)->files($this->chunkDirectory($userId, $uuid)),
            fn (string $f) => str_ends_with($f, '.part'),
        ));
    }

    /**
     * The upload's state. Someone else's upload, an unknown one and a
     * cancelled one look the same: not found.
     *
     * @return array<string, mixed>
     */
    private function meta(int $userId, string $uuid): array
    {
        return $this->readMeta($userId, $uuid) ?? throw CourseException::videoUploadNotFound();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readMeta(int $userId, string $uuid): ?array
    {
        $path = $this->chunkDirectory($userId, $uuid).'/meta.json';
        $disk = Storage::disk(self::CHUNK_DISK);

        if (! $disk->exists($path)) {
            return null;
        }

        $meta = json_decode((string) $disk->get($path), true);

        return is_array($meta) ? $meta : null;
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function writeMeta(int $userId, string $uuid, array $meta): void
    {
        Storage::disk(self::CHUNK_DISK)->put($this->chunkDirectory($userId, $uuid).'/meta.json', json_encode($meta));
    }

    public function videoDisk(): string
    {
        return (string) config('toolbox.courses.video_disk');
    }
}
