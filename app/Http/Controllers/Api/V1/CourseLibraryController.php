<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\CourseLibraryRequest;
use App\Services\Courses\CourseLearningQueryService;
use App\Services\Courses\CourseLibraryService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The course library (any signed-in user): public courses, and starting one.
 * After starting, the course opens through GET course-learning/{id} like any
 * assigned course.
 */
class CourseLibraryController extends Controller
{
    public function __construct(
        private readonly CourseLibraryService $library,
        private readonly CourseLearningQueryService $learning,
    ) {}

    public function index(CourseLibraryRequest $request): LengthAwarePaginator
    {
        return $this->library->index($request->user(), $request->validated());
    }

    /** 201 when it created their enrollment, 200 when they already had one. */
    public function start(Request $request, int $courseId): JsonResponse
    {
        ['created' => $created, 'enrollment' => $enrollment] = $this->library->start($request->user(), $courseId);

        return response()->json([
            'data' => ['created' => $created, 'enrollment' => $this->learning->presentEnrollment($enrollment)],
        ], $created ? 201 : 200);
    }
}
