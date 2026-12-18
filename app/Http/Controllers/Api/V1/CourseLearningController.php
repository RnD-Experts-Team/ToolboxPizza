<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Courses\CourseLearningQueryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The learner's courses. Any signed-in user; a course that is not assigned
 * to them (or cancelled, or not published) is a 404.
 */
class CourseLearningController extends Controller
{
    public function __construct(private readonly CourseLearningQueryService $reader) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->reader->index($request->user())]);
    }

    /**
     * Everything the course, player and quiz screens need. Stream links expire
     * (stream_expires_at): when playback fails with 403, read this again.
     */
    public function show(Request $request, int $courseId): JsonResponse
    {
        return response()->json(['data' => $this->reader->show($request->user(), $courseId)]);
    }
}
