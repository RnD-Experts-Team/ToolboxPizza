<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IncentiveDisputeAttachmentRequest;
use App\Http\Requests\Api\V1\IncentiveDisputeStoreRequest;
use App\Http\Requests\Api\V1\IncentiveMonthRequest;
use App\Services\Incentives\IncentiveDisputeQueryService;
use App\Services\Incentives\IncentiveDisputeService;
use Illuminate\Http\JsonResponse;

/**
 * Incentives: disputes. A store manager disputes points lost on a week the
 * Data service has published; Data decides.
 *
 *   GET  /v1/stores/{storeId}/incentive-weeks                          the store's published weeks (the form)
 *   POST /v1/stores/{storeId}/incentive-disputes                       submit - the submitter is the caller
 *   GET  /v1/stores/{storeId}/incentive-disputes                       the store's disputes (?month=Y-m)
 *   GET  /v1/stores/{storeId}/incentive-disputes/{disputeId}           one, with Data's decisions
 *   POST /v1/stores/{storeId}/incentive-disputes/{disputeId}/attachments  add files while the month is open
 *
 * {storeId} is the store code ("03795-00001"), which is also the store id the
 * Data service uses - no translation. It is not looked up in `stores`: the
 * cards are keyed by it, and pizzasys has already authorised the caller for
 * it (method + path + store).
 */
class IncentiveDisputeController extends Controller
{
    public function __construct(
        private readonly IncentiveDisputeService $disputes,
        private readonly IncentiveDisputeQueryService $query,
    ) {}

    public function weeks(string $storeId): JsonResponse
    {
        return response()->json(['store_id' => $storeId, 'data' => $this->query->weeks($storeId)]);
    }

    public function index(IncentiveMonthRequest $request, string $storeId): JsonResponse
    {
        $month = $request->validated('month');

        return response()->json([
            'store_id' => $storeId,
            'month' => $month,
            'data' => $this->query->disputes($storeId, $month !== null ? (string) $month : null),
        ]);
    }

    public function store(IncentiveDisputeStoreRequest $request, string $storeId): JsonResponse
    {
        $dispute = $this->disputes->submit(
            $request->user(),
            $storeId,
            (string) $request->validated('week_start'),
            (array) $request->validated('metrics', []),
            (string) $request->validated('explanation'),
            (array) $request->file('files', []),
        );

        return response()->json(['data' => $this->query->present($dispute->fresh())], 201);
    }

    public function show(string $storeId, int $disputeId): JsonResponse
    {
        return response()->json(['data' => $this->query->find($storeId, $disputeId)]);
    }

    public function storeAttachments(IncentiveDisputeAttachmentRequest $request, string $storeId, int $disputeId): JsonResponse
    {
        $dispute = $this->disputes->addAttachments($storeId, $disputeId, (array) $request->file('files', []));

        return response()->json(['data' => $this->query->present($dispute->fresh())], 201);
    }
}
