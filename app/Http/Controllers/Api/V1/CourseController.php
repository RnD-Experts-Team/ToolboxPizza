<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\CourseIndexRequest;
use App\Http\Requests\Api\V1\CourseStoreRequest;
use App\Http\Requests\Api\V1\CourseUpdateRequest;
use App\Models\Course;
use App\Services\Courses\CourseQueryService;
use App\Services\Courses\CourseService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * HQ's course list and builder (`manage courses`; the list also answers
 * `view course reports`, as the reports overview).
 *
 * Updates are one partial POST: title, description, cover, lesson order and the
 * status move (publish / archive / restore) all travel on POST courses/{id}.
 */
class CourseController extends Controller
{
    public function __construct(
        private readonly CourseService $courses,
        private readonly CourseQueryService $reader,
    ) {}

    /**
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function index(CourseIndexRequest $request): LengthAwarePaginator
    {
        return $this->reader->index($request->validated());
    }

    public function store(CourseStoreRequest $request): JsonResponse
    {
        $course = $this->courses->create($request->user(), $request->validated(), $request->file('cover'));

        return response()->json(['data' => $this->reader->show($course, $request->user())], 201);
    }

    public function show(Request $request, int $courseId): JsonResponse
    {
        return response()->json(['data' => $this->reader->show($this->find($courseId), $request->user())]);
    }

    public function update(CourseUpdateRequest $request, int $courseId): JsonResponse
    {
        $course = $this->courses->update(
            $this->find($courseId),
            collect($request->validated())->except('cover')->all(),
            $request->file('cover'),
        );

        return response()->json(['data' => $this->reader->show($course, $request->user())]);
    }

    private function find(int $courseId): Course
    {
        return Course::query()->findOrFail($courseId);
    }
}
