<?php

namespace Database\Seeders;

use App\Enums\IncentiveDisputeStatus;
use App\Enums\IncentiveMonthStatus;
use App\Models\IncDispute;
use App\Models\IncMonth;
use App\Models\IncPublishedWeek;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Local demo data for the dispute form. NOT called by DatabaseSeeder:
 *
 *   php artisan db:seed --class=IncentiveDisputeDemoSeeder
 *
 * The published cards (stores 99001-99004, weeks 2026-11-03 .. 2026-12-01)
 * are the Data service's demo cards, exported to data/incentive_published_weeks.json,
 * so both services show the same numbers. In real use they arrive over
 * data.v1.incentive.week.published; nothing here is published anywhere.
 *
 * Disputes 5001-5003 mirror the ones Data's IncentivesDemoSeeder ingests "as
 * if submitted in the Toolbox" (same ids, decision on 5001), so Data's later
 * decisions on them land here. New disputes get ids from 10000 on MySQL (see
 * the inc_disputes migration), clear of these and of Data's test ids.
 *
 * Re-running is safe: everything is upserted. A card already held with a
 * higher version (from NATS) is left alone.
 */
class IncentiveDisputeDemoSeeder extends Seeder
{
    public const STORES = ['99001', '99002', '99003', '99004'];

    public function run(): void
    {
        DB::transaction(function () {
            $this->cards();
            $this->months();
            $this->disputes();
        });
    }

    private function cards(): void
    {
        $cards = json_decode((string) file_get_contents(__DIR__.'/data/incentive_published_weeks.json'), true, 512, JSON_THROW_ON_ERROR);

        foreach ($cards as $card) {
            $row = IncPublishedWeek::query()
                ->where('week_start', $card['week_start'])
                ->where('store_id', $card['store_id'])
                ->first();

            if ($row !== null && $row->version > $card['version']) {
                continue;
            }

            ($row ?? new IncPublishedWeek(['week_start' => $card['week_start'], 'store_id' => $card['store_id']]))
                ->fill([
                    'version' => $card['version'],
                    'score' => $card['score'],
                    'label' => $card['label'],
                    'lines' => $card['lines'],
                    'closing' => $card['closing'],
                ])->save();
        }
    }

    /**
     * The two months the cards fall in, only if Data has not sent them yet:
     * November locked (its weeks cannot be disputed), December open. Same as
     * IncentiveCoverageDemoSeeder in December 2026.
     */
    private function months(): void
    {
        foreach (['2026-11' => IncentiveMonthStatus::Locked, '2026-12' => IncentiveMonthStatus::Open] as $month => $status) {
            IncMonth::query()->firstOrCreate(['month' => $month], [
                'status' => $status,
                'weeks' => IncMonth::majorityWeeksFor($month),
            ]);
        }
    }

    private function disputes(): void
    {
        $disputes = [
            [5001, '99002', '2026-11-10', 90002, 'HNR+ file had the walk-in cooler outage week.', IncentiveDisputeStatus::Decided,
                ['hnr' => ['pne_maintenance', 50.0]]],
            [5002, '99003', '2026-11-17', 90003, 'Online ordering closed because of the POS outage.', IncentiveDisputeStatus::UnderReview,
                ['closing' => null, 'portal' => null]],
            [5003, '99001', '2026-12-01', 90001, 'Portal tablet was broken two days.', IncentiveDisputeStatus::Submitted,
                ['portal' => null]],
        ];

        foreach ($disputes as [$id, $store, $week, $by, $explanation, $status, $metrics]) {
            $card = IncPublishedWeek::query()->where('store_id', $store)->where('week_start', $week)->firstOrFail();

            $dispute = IncDispute::query()->find($id) ?? new IncDispute;
            $dispute->id = $id;
            $dispute->fill([
                'store_id' => $store,
                'week_start' => $week,
                'explanation' => $explanation,
                'status' => $status,
                'submitted_by' => $by,
                'submitted_at' => $dispute->submitted_at ?? now(),
            ])->save();

            foreach ($metrics as $metric => $decision) {
                $snapshot = $card->snapshotFor($metric) ?? [];
                $lost = (float) ($snapshot['lost'] ?? 0);

                $dispute->items()->updateOrCreate(['metric' => $metric], [
                    'snapshot' => $snapshot,
                    'category' => $decision[0] ?? null,
                    'percent' => $decision[1] ?? null,
                    'points_returned' => $decision === null ? null : round($lost * $decision[1] / 100, 2),
                    'decided_at' => $decision === null ? null : now(),
                ]);
            }
        }
    }
}
