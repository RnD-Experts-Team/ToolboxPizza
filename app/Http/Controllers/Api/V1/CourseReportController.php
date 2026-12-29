<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\CourseEnrollmentSource;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\CourseReportRequest;
use App\Models\Course;
use App\Services\Courses\CourseReportExporter;
use App\Services\Courses\CourseReportQueryService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * HQ's course reports (`view course reports`). The overview of every course is
 * GET courses (CourseController), which this permission also opens.
 */
class CourseReportController extends Controller
{
    public function __construct(
        private readonly CourseReportQueryService $reports,
        private readonly CourseReportExporter $exporter,
    ) {}

    /**
     * The summary (changed only by `store`) and one page of the people table
     * (narrowed by every filter).
     */
    public function show(CourseReportRequest $request, int $courseId): JsonResponse
    {
        $course = Course::query()->findOrFail($courseId);
        $filters = $request->validated();
        $source = CourseEnrollmentSource::from($filters['source'] ?? CourseEnrollmentSource::Assigned->value);
        $people = $this->reports->people($course, $filters);

        return response()->json(['data' => [
            'course' => ['id' => $course->id, 'title' => $course->title, 'status' => $course->status->value, 'course_type' => $course->courseType?->present()],
            'source' => $source->value,
            'summary' => $this->reports->summary($course, ($filters['store'] ?? null) ?: null, $source),
            // People per source, for the Assigned / Self-started tabs.
            'source_counts' => $this->reports->sourceCounts($course, ($filters['store'] ?? null) ?: null),
            'people' => [
                'data' => $people->items(),
                'current_page' => $people->currentPage(),
                'per_page' => $people->perPage(),
                'total' => $people->total(),
                'last_page' => $people->lastPage(),
            ],
        ]]);
    }

    public function person(int $courseId, int $userId): JsonResponse
    {
        return response()->json(['data' => $this->reports->person(Course::query()->findOrFail($courseId), $userId)]);
    }

    public function export(CourseReportRequest $request, int $courseId): BinaryFileResponse
    {
        $course = Course::query()->findOrFail($courseId);
        $path = $this->exporter->export($course, $request->validated());

        return response()->download($path, $this->exporter->fileName($course, $request->validated('source')), [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend();
    }

    public function personCourses(int $userId): JsonResponse
    {
        return response()->json(['data' => $this->reports->personCourses($userId)]);
    }
}
