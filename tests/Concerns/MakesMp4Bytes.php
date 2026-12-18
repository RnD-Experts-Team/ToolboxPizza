<?php

namespace Tests\Concerns;

use App\Services\Courses\CourseVideoUploadService;
use Illuminate\Http\UploadedFile;

/**
 * Bytes finfo recognises as video/mp4 (an `ftyp mp42` box), padded to any
 * size. Small enough to upload in tests, real enough for the type check.
 */
trait MakesMp4Bytes
{
    protected function mp4Bytes(int $size = 4096): string
    {
        $header = "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom\x00\x00\x00\x08free";

        $body = '';
        for ($i = 0; strlen($header) + strlen($body) < $size; $i++) {
            $body .= chr($i % 251);
        }

        return substr($header.$body, 0, $size);
    }

    /**
     * A whole upload the way the browser does it - start, then every chunk -
     * through the service. Returns the upload uuid of a COMPLETE upload.
     */
    protected function completedUpload(
        int $userId,
        int $size = 50_000,
        int $chunks = 3,
        int $durationSeconds = 312,
        string $fileName = 'how-to-stretch-dough.mp4',
        ?int $height = 1080,
    ): string {
        $uploads = app(CourseVideoUploadService::class);
        $uuid = $uploads->start($userId, $chunks, $size, $fileName, $durationSeconds, 1920, $height)['upload_uuid'];

        foreach (str_split($this->mp4Bytes($size), (int) ceil($size / $chunks)) as $i => $part) {
            $uploads->storeChunk($userId, $uuid, $i, UploadedFile::fake()->createWithContent("{$i}.part", $part));
        }

        return $uuid;
    }
}
