<?php

namespace App\Services\Courses;

/**
 * A video file that was assembled from its chunks and verified, but has no
 * course_videos row yet. The caller writes the row (with the lesson) in one
 * transaction, then discards the chunks - or, if that transaction fails,
 * deletes this file and keeps the chunks so the admin can retry.
 */
final readonly class AssembledVideo
{
    public function __construct(
        public string $path,
        public string $mimeType,
        public int $sizeBytes,
    ) {}
}
