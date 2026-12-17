<?php

namespace Tests\Feature\Incentives;

use App\Models\IncMonth;
use App\Models\IncPerson;
use App\Services\EventConsume\EventRouter;
use App\Services\EventConsume\Handlers\IncentiveMonthUpdatedHandler;
use App\Services\EventConsume\Handlers\IncentivePersonUpsertedHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The people and month lists are copies of the Data service's, kept by
 * data.v1.incentive.* events.
 */
class IncentiveEventHandlersTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_router_and_consumer_config_cover_the_data_subjects(): void
    {
        $router = app(EventRouter::class);

        $this->assertSame(IncentivePersonUpsertedHandler::class, $router->resolve('data.v1.incentive.person.upserted'));
        $this->assertSame(IncentiveMonthUpdatedHandler::class, $router->resolve('data.v1.incentive.month.updated'));
        $this->assertContains('data.v1.incentive.>', array_column(config('nats.streams'), 'filter_subject'));

        config(['nats.dev_mode' => true]);
        $this->assertSame(
            IncentivePersonUpsertedHandler::class,
            (new EventRouter)->resolve('data.testing.v1.incentive.person.upserted'),
        );
    }

    public function test_a_person_is_created_then_updated(): void
    {
        $handler = app(IncentivePersonUpsertedHandler::class);

        $handler->handle(['id' => 'e1', 'type' => 'data.v1.incentive.person.upserted', 'data' => [
            'user_id' => 90001, 'name' => 'Rebecca Moore', 'position' => 'Store Manager',
            'shift' => 3, 'start_date' => '2024-03-01', 'active' => true,
        ]]);

        $this->assertDatabaseHas('inc_people', [
            'user_id' => 90001, 'name' => 'Rebecca Moore', 'position' => 'Store Manager',
            'shift' => 3, 'start_date' => '2024-03-01', 'active' => true,
        ]);

        $handler->handle(['data' => [
            'user_id' => 90001, 'name' => 'Rebecca Moore-Lane', 'position' => 'Senior',
            'shift' => null, 'start_date' => null, 'active' => false,
        ]]);

        $this->assertSame(1, IncPerson::query()->count());
        $this->assertDatabaseHas('inc_people', [
            'user_id' => 90001, 'name' => 'Rebecca Moore-Lane', 'position' => 'Senior',
            'shift' => null, 'start_date' => null, 'active' => false,
        ]);
    }

    public function test_a_person_with_an_unknown_position_is_refused(): void
    {
        $this->expectExceptionMessage('unknown position');

        app(IncentivePersonUpsertedHandler::class)->handle(['data' => [
            'user_id' => 90001, 'name' => 'X', 'position' => 'CEO', 'active' => true,
        ]]);
    }

    public function test_a_month_is_created_then_updated(): void
    {
        $handler = app(IncentiveMonthUpdatedHandler::class);

        $handler->handle(['data' => [
            'month' => '2026-12', 'status' => 'open',
            'weeks' => ['2026-12-08', '2026-12-01', '2026-12-15', '2026-12-22'],
        ]]);

        $month = IncMonth::query()->sole();
        $this->assertSame('open', $month->status->value);
        $this->assertSame(['2026-12-01', '2026-12-08', '2026-12-15', '2026-12-22'], $month->weeks);

        $handler->handle(['data' => ['month' => '2026-12', 'status' => 'locked', 'weeks' => ['2026-12-01']]]);

        $month = IncMonth::query()->sole();
        $this->assertSame('locked', $month->status->value);
        $this->assertSame(['2026-12-01'], $month->weeks);
    }

    public function test_a_month_with_a_bad_status_is_refused(): void
    {
        $this->expectExceptionMessage('unknown status');

        app(IncentiveMonthUpdatedHandler::class)->handle(['data' => ['month' => '2026-12', 'status' => 'closed', 'weeks' => []]]);
    }
}
