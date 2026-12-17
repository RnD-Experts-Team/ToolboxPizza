<?php

namespace Tests\Feature\Incentives;

use App\Models\IncDispute;
use App\Models\IncPublishedWeek;
use App\Services\EventConsume\EventRouter;
use App\Services\EventConsume\Handlers\IncentiveDisputeDecidedHandler;
use App\Services\EventConsume\Handlers\IncentiveWeekPublishedHandler;
use Database\Seeders\IncentiveDisputeDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * The published cards and the decisions on disputes, as the Data service
 * sends them over data.v1.incentive.*.
 */
class IncentiveDisputeEventHandlersTest extends TestCase
{
    use RefreshDatabase;

    private function card(int $version, float $laborLost = 18.6): array
    {
        return [
            'id' => 'e'.$version,
            'type' => 'data.v1.incentive.week.published',
            'time' => '2026-12-14T10:00:00+00:00',
            'data' => [
                'week_start' => '2026-12-01',
                'store_id' => '99001',
                'version' => $version,
                'score' => 76.13,
                'label' => 'Fantastic',
                'lines' => [
                    ['metric' => 'labor', 'label' => 'Labor', 'goal' => '18–21', 'actual' => 22.6, 'points' => 30 - $laborLost, 'max' => 30, 'lost' => $laborLost],
                    ['metric' => 'portal', 'label' => 'Portal', 'goal' => 90, 'actual' => 87.3, 'points' => 7.3, 'max' => 10, 'lost' => 2.7],
                ],
                'closing' => ['online' => 0, 'store' => 0, 'penalty' => 0],
            ],
        ];
    }

    public function test_the_router_covers_the_new_subjects(): void
    {
        $router = app(EventRouter::class);

        $this->assertSame(IncentiveWeekPublishedHandler::class, $router->resolve('data.v1.incentive.week.published'));
        $this->assertSame(IncentiveDisputeDecidedHandler::class, $router->resolve('data.v1.incentive.dispute.decided'));

        config(['nats.dev_mode' => true]);
        $dev = new EventRouter;
        $this->assertSame(IncentiveWeekPublishedHandler::class, $dev->resolve('data.testing.v1.incentive.week.published'));
        $this->assertSame(IncentiveDisputeDecidedHandler::class, $dev->resolve('data.testing.v1.incentive.dispute.decided'));
    }

    public function test_a_published_week_is_inserted_then_replaced_by_a_higher_version_only(): void
    {
        $handler = app(IncentiveWeekPublishedHandler::class);

        $handler->handle($this->card(1));
        $card = IncPublishedWeek::query()->sole();
        $this->assertSame('2026-12-01', substr((string) $card->week_start, 0, 10));
        $this->assertSame(1, $card->version);
        $this->assertSame(76.13, $card->score);
        $this->assertSame('Fantastic', $card->label);
        $this->assertSame(18.6, $card->line('labor')['lost']);
        $this->assertSame(['online' => 0, 'store' => 0, 'penalty' => 0], $card->closing);

        // The specialist edited after publishing: version 2 replaces it.
        $handler->handle($this->card(2, 5.0));
        $card = IncPublishedWeek::query()->sole();
        $this->assertSame(2, $card->version);
        $this->assertEquals(5.0, $card->line('labor')['lost']);

        // A redelivered version 1 is ignored.
        $handler->handle($this->card(1));
        $card = IncPublishedWeek::query()->sole();
        $this->assertSame(2, $card->version);
        $this->assertEquals(5.0, $card->line('labor')['lost']);

        // Bare payload (no envelope) works too.
        $handler->handle($this->card(3, 1.0)['data']);
        $this->assertSame(3, IncPublishedWeek::query()->sole()->version);
    }

    public function test_a_malformed_card_is_refused(): void
    {
        $bad = $this->card(1);
        unset($bad['data']['store_id']);

        $this->expectExceptionMessage('no store_id');
        app(IncentiveWeekPublishedHandler::class)->handle($bad);
    }

    private function dispute(): IncDispute
    {
        $dispute = IncDispute::query()->create([
            'store_id' => '99001', 'week_start' => '2026-12-01', 'explanation' => 'x',
            'status' => 'submitted', 'submitted_by' => 90001, 'submitted_at' => now(),
        ]);
        $dispute->items()->create(['metric' => 'labor', 'snapshot' => ['lost' => 18.6]]);
        $dispute->items()->create(['metric' => 'closing', 'snapshot' => ['online' => 1, 'store' => 0, 'lost' => 25]]);

        return $dispute;
    }

    private function decided(int $id, string $metric, ?string $category, float $percent, float $returned, string $time, string $status = 'under_review'): array
    {
        return [
            'type' => 'data.v1.incentive.dispute.decided',
            'time' => $time,
            'data' => [
                'dispute_id' => $id, 'metric' => $metric, 'category' => $category,
                'percent' => $percent, 'points_returned' => $returned, 'status' => $status,
            ],
        ];
    }

    public function test_a_decision_updates_the_line_and_the_dispute_status(): void
    {
        $dispute = $this->dispute();
        $handler = app(IncentiveDisputeDecidedHandler::class);

        $handler->handle($this->decided($dispute->id, 'labor', 'pne_maintenance', 50, 9.3, '2026-12-14T10:00:00+00:00'));

        $labor = $dispute->items()->where('metric', 'labor')->sole();
        $this->assertSame('pne_maintenance', $labor->category);
        $this->assertSame(50.0, $labor->percent);
        $this->assertSame(9.3, $labor->points_returned);
        $this->assertSame('2026-12-14T10:00:00+00:00', $labor->decided_at->utc()->toIso8601String());
        $this->assertSame('under_review', $dispute->fresh()->status->value);

        // A later decision replaces it.
        $handler->handle($this->decided($dispute->id, 'labor', 'upper_mgmt', 100, 18.6, '2026-12-14T11:00:00+00:00'));
        $labor->refresh();
        $this->assertSame('upper_mgmt', $labor->category);
        $this->assertSame(18.6, $labor->points_returned);

        // An older one arriving late does not.
        $handler->handle($this->decided($dispute->id, 'labor', 'pne_maintenance', 50, 9.3, '2026-12-14T10:30:00+00:00'));
        $this->assertSame('upper_mgmt', $labor->fresh()->category);

        // Rejecting the other line decides the dispute.
        $handler->handle($this->decided($dispute->id, 'closing', null, 0, 0, '2026-12-14T12:00:00+00:00', 'decided'));
        $closing = $dispute->items()->where('metric', 'closing')->sole();
        $this->assertNull($closing->category);
        $this->assertSame(0.0, $closing->points_returned);
        $this->assertNotNull($closing->decided_at);
        $this->assertSame('decided', $dispute->fresh()->status->value);
    }

    public function test_a_decision_on_an_unknown_dispute_or_line_is_logged_and_ignored(): void
    {
        Log::spy();
        $dispute = $this->dispute();
        $handler = app(IncentiveDisputeDecidedHandler::class);

        $handler->handle($this->decided(5001, 'hnr', 'pne_maintenance', 50, 3.5, '2026-12-14T10:00:00+00:00'));
        $handler->handle($this->decided($dispute->id, 'portal', 'pne_maintenance', 50, 1, '2026-12-14T10:00:00+00:00'));

        Log::shouldHaveReceived('warning')->twice();
        $this->assertSame('submitted', $dispute->fresh()->status->value);
        $this->assertSame(0, $dispute->items()->whereNotNull('decided_at')->count());
    }

    public function test_the_demo_seeder_is_rerunnable(): void
    {
        $this->travelTo('2026-12-14 10:00:00');

        $this->seed(IncentiveDisputeDemoSeeder::class);
        $this->seed(IncentiveDisputeDemoSeeder::class);

        $this->assertSame(20, IncPublishedWeek::query()->count());
        $this->assertSame(['99001', '99002', '99003', '99004'], IncPublishedWeek::query()->distinct()->orderBy('store_id')->pluck('store_id')->all());
        $this->assertSame(
            ['2026-11-03', '2026-11-10', '2026-11-17', '2026-11-24', '2026-12-01'],
            IncPublishedWeek::query()->distinct()->orderBy('week_start')->pluck('week_start')->map(fn ($w) => substr((string) $w, 0, 10))->all(),
        );
        $metrics = array_column(IncPublishedWeek::query()->first()->lines, 'metric');
        $this->assertSame(['labor', 'hnr', 'orders_vs_sales', 'overtime_hours', 'portal', 'transfer_in', 'items_turned_off'], $metrics);

        $this->assertSame([5001, 5002, 5003], IncDispute::query()->orderBy('id')->pluck('id')->all());
        $this->assertSame('decided', IncDispute::query()->find(5001)->status->value);
        $this->assertSame(3.5, IncDispute::query()->find(5001)->items()->sole()->points_returned);

        // A card already held at a higher version is left alone.
        IncPublishedWeek::query()->where('store_id', '99001')->where('week_start', '2026-12-01')->update(['version' => 7]);
        $this->seed(IncentiveDisputeDemoSeeder::class);
        $this->assertSame(7, IncPublishedWeek::query()->where('store_id', '99001')->where('week_start', '2026-12-01')->value('version'));
    }
}
