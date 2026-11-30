<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\LessonProgressRequest;
use App\Services\Courses\LessonProgressService;
use Illuminate\Http\JsonResponse;

/**
 * Watch progress for a video lesson. The player reports on play (empty
 * segments), pause, seek-back, every 30 s of playback, at the end, and on
 * leaving the page (fetch with keepalive - sendBeacon cannot send the token).
 */
class LessonProgressController extends Controller
{
    public function __construct(private readonly LessonProgressService $progress) {}

    public function store(LessonProgressRequest $request, int $courseId, int $lessonId): JsonResponse
    {
        return response()->json(['data' => $this->progress->record(
            $request->user(),
            $courseId,
            $lessonId,
            (array) $request->validated('segments'),
            (float) $request->validated('position'),
        )]);
    }
}
