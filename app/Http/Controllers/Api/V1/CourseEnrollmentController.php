<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\CourseEnrollmentUpdateRequest;
use App\Models\CourseEnrollment;
use App\Services\Courses\CourseAssignmentService;
use App\Services\Courses\CourseQueryService;
use Illuminate\Http\JsonResponse;

/**
 * HQ's hand on one person's enrollment (`manage courses`).
 */
class CourseEnrollmentController extends Controller
{
    public function __construct(
        private readonly CourseAssignmentService $assignments,
        private readonly CourseQueryService $reader,
    ) {}

    public function update(CourseEnrollmentUpdateRequest $request, int $enrollmentId): JsonResponse
    {
        $enrollment = $this->assignments->updateEnrollment(
            CourseEnrollment::query()->findOrFail($enrollmentId),
            $request->validated(),
        );

        return response()->json(['data' => $this->reader->presentEnrollment($enrollment)]);
    }

    /**
     * Not started → deleted. Started or completed → cancelled (kept in history).
     * The answer says which, so the UI can word it.
     */
    public function destroy(int $enrollmentId): JsonResponse
    {
        $result = $this->assignments->unassign(CourseEnrollment::query()->findOrFail($enrollmentId));

        return response()->json(['data' => ['id' => $enrollmentId, 'result' => $result]]);
    }
}
