<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\CourseVideoChunkRequest;
use App\Services\Courses\CourseVideoUploadService;
use Illuminate\Http\JsonResponse;

/**
 * One chunk of a course video. There is no "init" (the browser makes the
 * upload id) and no "complete" (POST courses/{id}/lessons assembles it).
 */
class CourseVideoUploadController extends Controller
{
    public function __construct(private readonly CourseVideoUploadService $uploads) {}

    public function chunk(CourseVideoChunkRequest $request, string $upload, int $chunkIndex): JsonResponse
    {
        if ($chunkIndex > CourseVideoUploadService::MAX_CHUNK_INDEX) {
            abort(404);
        }

        $size = $this->uploads->storeChunk(
            (int) $request->user()->id,
            strtolower($upload),
            $chunkIndex,
            $request->file('chunk'),
        );

        return response()->json([
            'data' => [
                'upload_id' => strtolower($upload),
                'chunk_index' => $chunkIndex,
                'size_bytes' => $size,
            ],
        ]);
    }
}
