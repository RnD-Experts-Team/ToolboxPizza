<?php

namespace App\Services\Incentives;

use App\Enums\IncentiveDisputeStatus;
use App\Exceptions\IncentiveException;
use App\Models\Attachment;
use App\Models\IncDispute;
use App\Models\IncDisputeItem;
use App\Models\IncMonth;
use App\Models\IncPublishedWeek;
use App\Models\User;
use App\Services\AttachmentService;
use App\Services\ToolboxEvents\ToolboxOutboxService;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * A store manager disputes points lost on a published week. The Data service
 * decides; this service only records the dispute and tells Data about it.
 *
 * The submitter is ALWAYS the caller, and each line's numbers are copied from
 * the published card here - never from the request. Data copies them from its
 * own card again on receipt, so the two agree by construction.
 *
 * Files are staged before the transaction and committed inside it
 * (AttachmentService::withStaged), and each write shares its transaction with
 * its outbox event, as in IncentiveCoverageService. No notification is sent
 * from here: Data notifies the specialist when the event arrives.
 */
class IncentiveDisputeService
{
    public const SUBJECT_SUBMITTED = 'toolbox.v1.incentive.dispute.submitted';

    public const SUBJECT_ATTACHMENT_ADDED = 'toolbox.v1.incentive.dispute.attachment_added';

    public function __construct(
        private readonly ToolboxOutboxService $outbox,
        private readonly AttachmentService $attachments,
    ) {}

    /**
     * @param  array<int, mixed>  $metrics
     * @param  array<int, UploadedFile>  $files
     */
    public function submit(User $caller, string $storeId, string $weekStart, array $metrics, string $explanation, array $files = []): IncDispute
    {
        $week = CarbonImmutable::createFromFormat('!Y-m-d', $weekStart)->format('Y-m-d');
        $metrics = array_values(array_unique(array_map(fn ($m) => trim((string) $m), $metrics)));
        $metrics = array_values(array_filter($metrics, fn (string $m) => $m !== ''));

        return $this->attachments->withStaged($files, function (array $staged) use ($caller, $storeId, $week, $metrics, $explanation) {
            return DB::transaction(function () use ($caller, $storeId, $week, $metrics, $explanation, $staged) {
                // Locking the card serialises two submissions for the same
                // store and week, so the "once per metric" check below holds.
                $card = IncPublishedWeek::query()
                    ->where('store_id', $storeId)
                    ->where('week_start', $week)
                    ->lockForUpdate()
                    ->first();
                if ($card === null) {
                    throw IncentiveException::weekNotPublished($storeId, $week);
                }

                $this->assertMonthOpen($week);

                if ($metrics === []) {
                    throw IncentiveException::noMetrics();
                }

                $snapshots = [];
                foreach ($metrics as $metric) {
                    $snapshot = $card->snapshotFor($metric);
                    if ($snapshot === null) {
                        throw IncentiveException::unknownMetric($metric);
                    }
                    if ((float) $snapshot['lost'] <= 0) {
                        throw IncentiveException::metricNotLost($metric);
                    }
                    $snapshots[$metric] = $snapshot;
                }

                $taken = IncDisputeItem::query()
                    ->join('inc_disputes', 'inc_disputes.id', '=', 'inc_dispute_items.dispute_id')
                    ->where('inc_disputes.store_id', $storeId)
                    ->where('inc_disputes.week_start', $week)
                    ->whereIn('inc_dispute_items.metric', $metrics)
                    ->orderBy('inc_dispute_items.id')
                    ->first(['inc_dispute_items.metric', 'inc_dispute_items.dispute_id']);
                if ($taken !== null) {
                    throw IncentiveException::metricAlreadyDisputed((string) $taken->metric, (int) $taken->dispute_id);
                }

                $dispute = IncDispute::query()->create([
                    'store_id' => $storeId,
                    'week_start' => $week,
                    'explanation' => trim($explanation),
                    'status' => IncentiveDisputeStatus::Submitted,
                    'submitted_by' => (int) $caller->id,
                    'submitted_at' => now(),
                ]);

                foreach ($snapshots as $metric => $snapshot) {
                    $dispute->items()->create(['metric' => $metric, 'snapshot' => $snapshot]);
                }

                $files = $this->attachments->commit($dispute, $staged);

                $this->outbox->publish(self::SUBJECT_SUBMITTED, [
                    'dispute_id' => (int) $dispute->id,
                    'store_id' => $dispute->store_id,
                    'week_start' => $week,
                    'metrics' => array_keys($snapshots),
                    'explanation' => $dispute->explanation,
                    'attachments' => array_map(fn (Attachment $a) => $this->attachmentPayload($a), $files),
                    'submitted_by_user_id' => (int) $dispute->submitted_by,
                    'submitted_at' => $dispute->submitted_at->utc()->toIso8601String(),
                ]);

                return $dispute;
            });
        });
    }

    /**
     * Add files to a dispute after submitting it, until its month is locked.
     *
     * @param  array<int, UploadedFile>  $files
     */
    public function addAttachments(string $storeId, int $disputeId, array $files): IncDispute
    {
        return $this->attachments->withStaged($files, function (array $staged) use ($storeId, $disputeId) {
            return DB::transaction(function () use ($storeId, $disputeId, $staged) {
                $dispute = IncDispute::query()->where('store_id', $storeId)->lockForUpdate()->find($disputeId);
                if ($dispute === null) {
                    throw IncentiveException::disputeNotFound($disputeId);
                }

                $this->assertMonthOpen((string) $dispute->week_start);

                foreach ($this->attachments->commit($dispute, $staged) as $attachment) {
                    $this->outbox->publish(self::SUBJECT_ATTACHMENT_ADDED, [
                        'dispute_id' => (int) $dispute->id,
                        'attachment' => $this->attachmentPayload($attachment),
                    ]);
                }

                return $dispute;
            });
        });
    }

    /**
     * A week can be disputed while its month is open. A week no month claims
     * yet (Data has not sent the month) is allowed.
     */
    private function assertMonthOpen(string $weekStart): void
    {
        $month = IncMonth::containing(CarbonImmutable::createFromFormat('!Y-m-d', substr($weekStart, 0, 10)));
        if ($month !== null && ! $month->isOpen()) {
            throw IncentiveException::monthLocked($month->month, $month->status->value);
        }
    }

    /** @return array{name: string, url: string} */
    private function attachmentPayload(Attachment $attachment): array
    {
        return ['name' => (string) $attachment->original_name, 'url' => $attachment->url];
    }
}
