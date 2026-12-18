<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\CourseAssignmentStoreRequest;
use App\Http\Requests\Api\V1\CourseAudienceRequest;
use App\Models\Course;
use App\Services\Courses\CourseAssignmentService;
use App\Services\Courses\CourseAudienceResolver;
use Illuminate\Http\JsonResponse;

/**
 * Choosing who gets a course (`manage courses`).
 */
class CourseAssignmentController extends Controller
{
    public function __construct(
        private readonly CourseAssignmentService $assignments,
        private readonly CourseAudienceResolver $audience,
    ) {}

    /**
     * Everything the assign screen's pickers need in one read: stores and roles
     * with head-counts, and - only when searching - matching people with their
     * stores. Also finds a person for the reports.
     */
    public function audience(CourseAudienceRequest $request): JsonResponse
    {
        $search = trim((string) $request->validated('search', ''));

        return response()->json(['data' => [
            'stores' => $this->audience->stores(),
            'roles' => $this->audience->roles(),
            'people' => $search !== '' ? $this->audience->searchPeople($search) : [],
        ]]);
    }

    /**
     * `dry_run: true` → 200 with the preview counts, nothing written.
     * Otherwise   → 201 with the same counts and the new assignment id.
     */
    public function store(CourseAssignmentStoreRequest $request, int $courseId): JsonResponse
    {
        $dryRun = $request->boolean('dry_run');

        $result = $this->assignments->assign(
            Course::query()->findOrFail($courseId),
            $request->user(),
            $request->safe()->except(['dry_run', 'announce']),
            $dryRun,
            $request->boolean('announce', true),
        );

        return response()->json(['data' => $result + ['dry_run' => $dryRun]], $dryRun ? 200 : 201);
    }
}
