<?php

namespace App\Services\Incentives;

use App\Exceptions\IncentiveException;
use App\Models\Attachment;
use App\Models\IncDispute;
use App\Models\IncDisputeItem;
use App\Models\IncMonth;
use App\Models\IncPublishedWeek;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The reads behind the dispute form: a store's published weeks (what can be
 * disputed) and its disputes with Data's decisions.
 */
class IncentiveDisputeQueryService
{
    /**
     * Every published week of the store, newest first. `open` says whether
     * the week can still be disputed (its month is not locked/finalized); each
     * line says whether it can be picked and, if already disputed, by which
     * dispute.
     *
     * @return array<int, array<string, mixed>>
     */
    public function weeks(string $storeId): array
    {
        $cards = IncPublishedWeek::query()
            ->where('store_id', $storeId)
            ->orderByDesc('week_start')
            ->get();

        if ($cards->isEmpty()) {
            return [];
        }

        $months = IncMonth::query()->get();

        // metric => dispute id, per week.
        $taken = IncDisputeItem::query()
            ->join('inc_disputes', 'inc_disputes.id', '=', 'inc_dispute_items.dispute_id')
            ->where('inc_disputes.store_id', $storeId)
            ->get(['inc_disputes.week_start', 'inc_dispute_items.metric', 'inc_dispute_items.dispute_id'])
            ->groupBy(fn ($row) => substr((string) $row->week_start, 0, 10))
            ->map(fn (Collection $rows) => $rows->mapWithKeys(fn ($r) => [(string) $r->metric => (int) $r->dispute_id])->all());

        return $cards->map(function (IncPublishedWeek $card) use ($months, $taken) {
            $week = substr((string) $card->week_start, 0, 10);
            $month = $this->monthOf($months, $week);
            $open = $month === null || $month->isOpen();
            $disputed = $taken->get($week, []);

            $line = fn (string $metric, float $lost) => [
                'disputed_by' => $disputed[$metric] ?? null,
                'can_dispute' => $open && $lost > 0 && ! isset($disputed[$metric]),
            ];

            $lines = array_map(function ($l) use ($line) {
                $l = (array) $l;
                $metric = (string) ($l['metric'] ?? '');

                return [
                    'metric' => $metric,
                    'label' => $l['label'] ?? $metric,
                    'goal' => $l['goal'] ?? null,
                    'actual' => $l['actual'] ?? null,
                    'points' => $l['points'] ?? null,
                    'max' => $l['max'] ?? null,
                    'lost' => (float) ($l['lost'] ?? 0),
                ] + $line($metric, (float) ($l['lost'] ?? 0));
            }, array_values((array) $card->lines));

            $closing = (array) $card->closing;
            $penalty = (float) ($closing['penalty'] ?? 0);

            return [
                'week_start' => $week,
                'week_end' => CarbonImmutable::parse($week)->addDays(6)->format('Y-m-d'),
                'month' => $month?->month,
                'month_status' => $month?->status->value,
                'open' => $open,
                'version' => (int) $card->version,
                'score' => $card->score,
                'label' => $card->label,
                'lines' => $lines,
                'closing' => [
                    'metric' => IncPublishedWeek::CLOSING,
                    'online' => $closing['online'] ?? 0,
                    'store' => $closing['store'] ?? 0,
                    'penalty' => $penalty,
                ] + $line(IncPublishedWeek::CLOSING, $penalty),
                'received_at' => $card->updated_at?->utc()->toIso8601String(),
            ];
        })->values()->all();
    }

    /**
     * The store's disputes, newest first. `?month=Y-m` narrows to the weeks of
     * that KPI month (its calendar month until Data has sent the month).
     *
     * @return array<int, array<string, mixed>>
     */
    public function disputes(string $storeId, ?string $month): array
    {
        $query = IncDispute::query()
            ->with(['items', 'attachments', 'submitter'])
            ->where('store_id', $storeId)
            ->orderByDesc('submitted_at')
            ->orderByDesc('id');

        if ($month !== null) {
            $row = IncMonth::query()->where('month', $month)->first();
            $weeks = array_values(array_filter((array) $row?->weeks, 'is_string'));

            if ($weeks !== []) {
                $query->whereIn('week_start', $weeks);
            } else {
                $first = CarbonImmutable::createFromFormat('!Y-m', $month);
                $query->whereBetween('week_start', [$first->format('Y-m-d'), $first->endOfMonth()->format('Y-m-d')]);
            }
        }

        $disputes = $query->get();
        $labels = $this->labels($storeId, $disputes->pluck('week_start')->map(fn ($w) => substr((string) $w, 0, 10))->unique()->all());
        $months = IncMonth::query()->get();

        return $disputes->map(fn (IncDispute $d) => $this->present($d, $labels, $months))->all();
    }

    /** @return array<string, mixed> */
    public function find(string $storeId, int $disputeId): array
    {
        $dispute = IncDispute::query()->where('store_id', $storeId)->find($disputeId);
        if ($dispute === null) {
            throw IncentiveException::disputeNotFound($disputeId);
        }

        return $this->present($dispute);
    }

    /**
     * @param  array<string, array<string, string>>|null  $labels  week => metric => label
     * @param  Collection<int, IncMonth>|null  $months
     * @return array<string, mixed>
     */
    public function present(IncDispute $d, ?array $labels = null, ?Collection $months = null): array
    {
        $d->loadMissing(['items', 'attachments', 'submitter']);

        $week = substr((string) $d->week_start, 0, 10);
        $labels ??= $this->labels((string) $d->store_id, [$week]);
        $month = $this->monthOf($months ?? IncMonth::query()->get(), $week);

        $items = $d->items->map(fn (IncDisputeItem $i) => [
            'metric' => $i->metric,
            'label' => $labels[$week][$i->metric] ?? ($i->metric === IncPublishedWeek::CLOSING ? 'Closing' : $i->metric),
            'snapshot' => $i->snapshot,
            'decision' => $i->decided_at === null ? null : [
                'category' => $i->category,
                'approved' => $i->category !== null,
                'percent' => $i->percent,
                'points_returned' => $i->points_returned,
                'decided_at' => $i->decided_at->utc()->toIso8601String(),
            ],
        ])->values()->all();

        return [
            'id' => (int) $d->id,
            'store_id' => $d->store_id,
            'week_start' => $week,
            'month' => $month?->month,
            'month_status' => $month?->status->value,
            'open' => $month === null || $month->isOpen(),
            'status' => $d->status->value,
            'explanation' => $d->explanation,
            'submitted_by_user_id' => (int) $d->submitted_by,
            'submitted_by_name' => $d->submitter?->name,
            'submitted_at' => $d->submitted_at?->utc()->toIso8601String(),
            'points_returned' => round((float) $d->items->sum(fn (IncDisputeItem $i) => (float) $i->points_returned), 2),
            'items' => $items,
            'attachments' => $d->attachments->map(fn (Attachment $a) => [
                'id' => (int) $a->id,
                'name' => $a->original_name,
                'url' => $a->url,
                'mime_type' => $a->mime_type,
                'size' => (int) $a->size,
            ])->values()->all(),
        ];
    }

    /**
     * Line labels from the published cards.
     *
     * @param  array<int, string>  $weeks
     * @return array<string, array<string, string>>
     */
    private function labels(string $storeId, array $weeks): array
    {
        if ($weeks === []) {
            return [];
        }

        return IncPublishedWeek::query()
            ->where('store_id', $storeId)
            ->whereIn('week_start', array_values($weeks))
            ->get()
            ->mapWithKeys(fn (IncPublishedWeek $c) => [
                substr((string) $c->week_start, 0, 10) => collect((array) $c->lines)
                    ->mapWithKeys(fn ($l) => [(string) ($l['metric'] ?? '') => (string) ($l['label'] ?? $l['metric'] ?? '')])
                    ->all() + [IncPublishedWeek::CLOSING => 'Closing'],
            ])
            ->all();
    }

    /** @param  Collection<int, IncMonth>  $months */
    private function monthOf(Collection $months, string $week): ?IncMonth
    {
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $week);

        return $months->first(fn (IncMonth $m) => in_array($week, (array) $m->weeks, true))
            ?? $months->first(fn (IncMonth $m) => $m->covers($day));
    }
}
