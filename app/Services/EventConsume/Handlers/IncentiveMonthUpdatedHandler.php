<?php

namespace App\Services\EventConsume\Handlers;

use App\Enums\IncentiveMonthStatus;
use App\Models\IncMonth;
use App\Services\EventConsume\EventHandlerInterface;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * `data.v1.incentive.month.updated` - a full snapshot of one KPI month:
 *   {month: 'Y-m', status: open|locked|finalized, weeks: ['Y-m-d', ...]}
 *
 * Each week is a Tuesday; the week runs Tuesday..Monday. Upsert on month.
 */
class IncentiveMonthUpdatedHandler implements EventHandlerInterface
{
    public function handle(array $event): void
    {
        $m = is_array(data_get($event, 'data')) ? data_get($event, 'data') : $event;

        $month = (string) data_get($m, 'month', '');
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            throw new \Exception('IncentiveMonthUpdatedHandler: missing/invalid month');
        }

        $status = IncentiveMonthStatus::tryFrom((string) data_get($m, 'status'));
        if ($status === null) {
            throw new \Exception("IncentiveMonthUpdatedHandler: month {$month} has an unknown status");
        }

        $weeks = data_get($m, 'weeks');
        if (! is_array($weeks)) {
            throw new \Exception("IncentiveMonthUpdatedHandler: month {$month} has no weeks list");
        }

        $starts = [];
        foreach ($weeks as $week) {
            // A plain date, or an object naming its start.
            $value = is_array($week) ? ($week['week_start'] ?? $week['start'] ?? null) : $week;
            if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}/', $value)) {
                throw new \Exception("IncentiveMonthUpdatedHandler: month {$month} has an invalid week");
            }
            $starts[] = CarbonImmutable::parse(substr($value, 0, 10))->format('Y-m-d');
        }
        $starts = array_values(array_unique($starts));
        sort($starts);

        DB::transaction(function () use ($month, $status, $starts) {
            IncMonth::query()->updateOrCreate(['month' => $month], [
                'status' => $status,
                'weeks' => $starts,
            ]);
        });
    }
}
