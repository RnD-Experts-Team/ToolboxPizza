<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\CourseVideoChunkRequest;
use App\Http\Requests\Api\V1\CourseVideoUploadStartRequest;
use App\Services\Courses\CourseVideoUploadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Chunked upload of a course video, the NotificationsPizza way
 * (`manage courses`):
 *
 *   start  → the server issues the upload uuid and the chunk size
 *   chunk  → 202 pending, or 201 complete once the last chunk is in
 *   cancel → the upload and anything assembled are deleted
 *
 * A complete upload becomes a lesson's video with POST courses/{id}/lessons
 * {type: video, upload_uuid}.
 */
class CourseVideoUploadController extends Controller
{
    public function __construct(private readonly CourseVideoUploadService $uploads) {}

    public function start(CourseVideoUploadStartRequest $request): JsonResponse
    {
        $data = $request->validated();

        return response()->json(['data' => $this->uploads->start(
            (int) $request->user()->id,
            (int) $data['total_chunks'],
            (int) $data['total_size'],
            (string) $data['file_name'],
            (int) $data['duration_seconds'],
            isset($data['width']) ? (int) $data['width'] : null,
            isset($data['height']) ? (int) $data['height'] : null,
        )], 201);
    }

    public function chunk(CourseVideoChunkRequest $request, string $uploadUuid, int $chunkIndex): JsonResponse
    {
        $result = $this->uploads->storeChunk(
            (int) $request->user()->id,
            strtolower($uploadUuid),
            $chunkIndex,
            $request->file('chunk'),
        );

        return response()->json(
            ['data' => ['upload_uuid' => strtolower($uploadUuid), 'chunk_index' => $chunkIndex] + $result],
            $result['status'] === CourseVideoUploadService::COMPLETE ? 201 : 202,
        );
    }

    public function cancel(Request $request, string $uploadUuid): JsonResponse
    {
        $this->uploads->cancel((int) $request->user()->id, strtolower($uploadUuid));

        return response()->json(['data' => ['upload_uuid' => strtolower($uploadUuid), 'status' => 'cancelled']]);
    }
}
