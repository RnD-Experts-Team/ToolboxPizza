<?php

namespace Database\Seeders;

use App\Enums\IncentiveMonthStatus;
use App\Models\IncCoverage;
use App\Models\IncMonth;
use App\Models\IncPerson;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * Local demo data for the coverage form. NOT called by DatabaseSeeder:
 *
 *   php artisan db:seed --class=IncentiveCoverageDemoSeeder
 *
 * The user ids match the Data service's demo people. In real use both lists
 * arrive over data.v1.incentive.*; nothing here is published anywhere.
 * Re-running is safe (everything is upserted).
 */
class IncentiveCoverageDemoSeeder extends Seeder
{
    public function run(): void
    {
        $today = CarbonImmutable::today();

        $people = [
            [90001, 'Rebecca Moore', 'Store Manager', 3, '2024-03-01'],
            [90002, 'Nadia Hassan', 'Store Manager', 3, '2023-09-15'],
            [90003, 'Omar Khalil', 'Store Manager', 2, '2025-01-10'],
            [90004, 'Sara Lopez', 'Doubler', 2, '2024-06-01'],
            [90005, 'Jack Turner', 'Senior', 3, '2022-01-01'],
            // A new hire: in their first month, so cannot cover.
            [90006, 'Ali New', 'Store Manager', 2, $today->startOfMonth()->format('Y-m-d')],
        ];

        foreach ($people as [$id, $name, $position, $shift, $start]) {
            IncPerson::query()->updateOrCreate(['user_id' => $id], [
                'name' => $name,
                'position' => $position,
                'shift' => $shift,
                'start_date' => $start,
                'active' => true,
            ]);
        }

        $current = $today->format('Y-m');
        $previous = $today->startOfMonth()->subMonth()->format('Y-m');

        $currentWeeks = IncMonth::majorityWeeksFor($current);

        IncMonth::query()->updateOrCreate(['month' => $current], [
            'status' => IncentiveMonthStatus::Open,
            'weeks' => $currentWeeks,
        ]);
        IncMonth::query()->updateOrCreate(['month' => $previous], [
            'status' => IncentiveMonthStatus::Locked,
            'weeks' => IncMonth::majorityWeeksFor($previous),
        ]);

        // Two sample coverages in the first week of the open month, skipped if
        // those days have not happened yet.
        $firstWeek = CarbonImmutable::parse($currentWeeks[0]);
        $samples = [
            [$firstWeek->addDays(1), 90001, 90002, 'Demo: covered the evening shift.'],
            [$firstWeek->addDays(3), 90001, 90003, null],
        ];

        foreach ($samples as [$date, $absent, $coverer, $note]) {
            if ($date->gt($today)) {
                continue;
            }

            $exists = IncCoverage::query()
                ->where('date', $date->format('Y-m-d'))
                ->where('absent_user_id', $absent)
                ->where('covered_by_user_id', $coverer)
                ->exists();

            if (! $exists) {
                IncCoverage::query()->create([
                    'date' => $date->format('Y-m-d'),
                    'absent_user_id' => $absent,
                    'covered_by_user_id' => $coverer,
                    'note' => $note,
                ]);
            }
        }
    }
}
