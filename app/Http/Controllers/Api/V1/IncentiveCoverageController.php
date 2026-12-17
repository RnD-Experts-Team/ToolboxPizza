<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IncentiveCoverageDestroyRequest;
use App\Http\Requests\Api\V1\IncentiveCoverageStoreRequest;
use App\Http\Requests\Api\V1\IncentiveMonthRequest;
use App\Services\Incentives\IncentiveCoverageService;
use App\Services\Incentives\IncentiveQueryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Incentives: coverages. "I went to <absent>'s store and covered for them."
 *
 *   GET    /v1/incentive-people                  who can be picked as absent (active, not me)
 *   POST   /v1/incentive-coverages               record one - the coverer is always the caller
 *   GET    /v1/incentive-coverages/mine          mine this month: covered / was_covered
 *   GET    /v1/incentive-coverages               the whole month, deleted ones too (specialist)
 *   DELETE /v1/incentive-coverages/{id}          soft delete with a reason
 *
 * Not under stores/{storeId}: the coverer usually holds no role at the absent
 * person's store. Who may call which is pizzasys's rule (method + path).
 */
class IncentiveCoverageController extends Controller
{
    public function __construct(
        private readonly IncentiveCoverageService $coverages,
        private readonly IncentiveQueryService $query,
    ) {}

    public function people(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->query->people((int) $request->user()->id)]);
    }

    public function store(IncentiveCoverageStoreRequest $request): JsonResponse
    {
        $coverage = $this->coverages->record(
            $request->user(),
            (string) $request->validated('date'),
            (int) $request->validated('absent_user_id'),
            $request->validated('note'),
        );

        return response()->json(['data' => $this->query->present($coverage)], 201);
    }

    public function mine(IncentiveMonthRequest $request): JsonResponse
    {
        return response()->json($this->query->mine((int) $request->user()->id, $request->month()));
    }

    public function index(IncentiveMonthRequest $request): JsonResponse
    {
        return response()->json($this->query->month($request->month()));
    }

    public function destroy(IncentiveCoverageDestroyRequest $request, int $coverageId): JsonResponse
    {
        $coverage = $this->coverages->delete($request->user(), $coverageId, (string) $request->validated('reason'));

        return response()->json(['data' => $this->query->present($coverage)]);
    }
}
