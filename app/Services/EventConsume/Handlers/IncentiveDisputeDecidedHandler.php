<?php

namespace App\Services\EventConsume\Handlers;

use App\Enums\IncentiveDisputeStatus;
use App\Models\IncDispute;
use App\Services\EventConsume\EventHandlerInterface;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * `data.v1.incentive.dispute.decided` - the Data service's decision on one
 * line of one of OUR disputes:
 *   {dispute_id, metric, category|null, percent, points_returned, status}
 *
 * `dispute_id` is this service's id. category null = rejected. A decision can
 * be changed later; the later one replaces the earlier. The envelope's `time`
 * is the decision time, so a redelivered OLDER decision never overwrites a
 * newer one.
 *
 * The dispute's status is recomputed from its lines the way Data computes it
 * (every line decided → decided, else under_review), so it stays right however
 * the events are ordered.
 *
 * An unknown dispute or line is logged and dropped, not retried: it will never
 * appear (e.g. Data's demo disputes in a fresh Toolbox database).
 */
class IncentiveDisputeDecidedHandler implements EventHandlerInterface
{
    public function handle(array $event): void
    {
        $d = is_array(data_get($event, 'data')) ? data_get($event, 'data') : $event;

        $disputeId = filter_var(data_get($d, 'dispute_id'), FILTER_VALIDATE_INT);
        if (! is_int($disputeId) || $disputeId <= 0) {
            throw new \Exception('IncentiveDisputeDecidedHandler: missing/invalid dispute_id');
        }

        $metric = trim((string) data_get($d, 'metric', ''));
        if ($metric === '') {
            throw new \Exception("IncentiveDisputeDecidedHandler: dispute {$disputeId} decision has no metric");
        }

        $category = data_get($d, 'category');
        $category = is_string($category) && trim($category) !== '' ? trim($category) : null;
        $percent = is_numeric(data_get($d, 'percent')) ? (float) data_get($d, 'percent') : 0.0;
        $returned = is_numeric(data_get($d, 'points_returned')) ? (float) data_get($d, 'points_returned') : 0.0;

        $time = data_get($event, 'time');
        try {
            $decidedAt = is_string($time) && $time !== '' ? CarbonImmutable::parse($time) : CarbonImmutable::now();
        } catch (\Throwable) {
            $decidedAt = CarbonImmutable::now();
        }

        DB::transaction(function () use ($disputeId, $metric, $category, $percent, $returned, $decidedAt) {
            $dispute = IncDispute::query()->lockForUpdate()->find($disputeId);
            if ($dispute === null) {
                Log::warning('IncentiveDisputeDecidedHandler: unknown dispute, decision ignored', [
                    'dispute_id' => $disputeId, 'metric' => $metric,
                ]);

                return;
            }

            $item = $dispute->items()->where('metric', $metric)->first();
            if ($item === null) {
                Log::warning('IncentiveDisputeDecidedHandler: the dispute has no such line, decision ignored', [
                    'dispute_id' => $disputeId, 'metric' => $metric,
                ]);

                return;
            }

            if ($item->decided_at !== null && $item->decided_at->gt($decidedAt)) {
                Log::info('IncentiveDisputeDecidedHandler: ignored a decision older than the one held', [
                    'dispute_id' => $disputeId, 'metric' => $metric,
                ]);

                return;
            }

            $item->fill([
                'category' => $category,
                'percent' => $category === null ? 0.0 : $percent,
                'points_returned' => $category === null ? 0.0 : $returned,
                'decided_at' => $decidedAt,
            ])->save();

            $undecided = $dispute->items()->whereNull('decided_at')->exists();
            $dispute->status = $undecided ? IncentiveDisputeStatus::UnderReview : IncentiveDisputeStatus::Decided;
            $dispute->save();
        });
    }
}
