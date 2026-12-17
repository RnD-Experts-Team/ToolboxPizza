<?php

namespace Tests\Feature\Incentives;

use App\Models\IncCoverage;
use App\Models\IncMonth;
use App\Models\IncPerson;
use Database\Seeders\IncentiveCoverageDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IncentiveDemoDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_demo_seeder_is_rerunnable_and_skips_future_samples(): void
    {
        $this->travelTo('2026-12-14 10:00:00');

        $this->seed(IncentiveCoverageDemoSeeder::class);
        $this->seed(IncentiveCoverageDemoSeeder::class);

        $this->assertSame(6, IncPerson::query()->count());
        $this->assertSame('2026-12-01', IncPerson::query()->where('user_id', 90006)->value('start_date'));
        $this->assertSame('open', IncMonth::query()->where('month', '2026-12')->sole()->status->value);
        $this->assertSame('locked', IncMonth::query()->where('month', '2026-11')->sole()->status->value);
        $this->assertSame(['2026-12-02', '2026-12-04'], IncCoverage::query()->orderBy('date')->pluck('date')->all());

        // Early in a month the sample days have not happened yet.
        // February 2027's first week starts Tue 02-02; on 02-01 it has not begun.
        $this->travelTo('2027-02-01 10:00:00');
        IncCoverage::query()->forceDelete();
        $this->seed(IncentiveCoverageDemoSeeder::class);
        $this->assertSame(0, IncCoverage::query()->count());
    }

    public function test_the_demo_person_command_upserts(): void
    {
        $this->artisan('incentives:demo-person', ['user_id' => 812, 'name' => 'Tester'])->assertSuccessful();
        $this->artisan('incentives:demo-person', ['user_id' => 812, 'name' => 'Tester Two', '--position' => 'Doubler', '--shift' => 2, '--start' => '2025-05-01'])
            ->assertSuccessful();

        $this->assertDatabaseHas('inc_people', [
            'user_id' => 812, 'name' => 'Tester Two', 'position' => 'Doubler', 'shift' => 2, 'start_date' => '2025-05-01', 'active' => true,
        ]);
        $this->assertSame(1, IncPerson::query()->count());

        $this->artisan('incentives:demo-person', ['user_id' => 812, 'name' => 'X', '--position' => 'Boss'])->assertFailed();
        $this->artisan('incentives:demo-person', ['user_id' => 812, 'name' => 'X', '--start' => '2025-13-40'])->assertFailed();
    }
}
