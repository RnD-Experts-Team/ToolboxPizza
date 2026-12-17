<?php

namespace Tests\Feature\Incentives;

use App\Models\Attachment;
use App\Models\IncDispute;
use App\Models\IncDisputeItem;
use App\Models\IncMonth;
use App\Models\IncPublishedWeek;
use App\Models\ToolboxOutboxEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * Disputes: a store manager disputes points lost on a published week. Runs
 * through the real auth middleware (FakesAuthServer stands in for pizzasys).
 *
 * "Today" is Monday 2026-12-14. December (weeks 12-01 .. 12-22) is open,
 * November (11-03 .. 11-24) locked. Week 2026-10-27 belongs to no month here.
 */
class IncentiveDisputeTest extends TestCase
{
    use FakesAuthServer, RefreshDatabase;

    private const STORE = '99001';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-14 10:00:00');
        Storage::fake('public');

        IncMonth::query()->create(['month' => '2026-12', 'status' => 'open', 'weeks' => IncMonth::majorityWeeksFor('2026-12')]);
        IncMonth::query()->create(['month' => '2026-11', 'status' => 'locked', 'weeks' => IncMonth::majorityWeeksFor('2026-11')]);

        $this->card(self::STORE, '2026-12-01');
        $this->card(self::STORE, '2026-12-08', version: 2, closingPenalty: 25);
        $this->card(self::STORE, '2026-11-24');
        $this->card(self::STORE, '2026-10-27');
        $this->card('99002', '2026-12-01');

        $this->signInAs(90001, 'Rebecca Moore');
    }

    private function card(string $store, string $week, int $version = 1, float $closingPenalty = 0): IncPublishedWeek
    {
        return IncPublishedWeek::query()->create([
            'week_start' => $week,
            'store_id' => $store,
            'version' => $version,
            'score' => 72.5,
            'label' => 'Fantastic',
            'lines' => [
                ['metric' => 'labor', 'label' => 'Labor', 'goal' => '18–21', 'actual' => 22.6, 'points' => 11.4, 'max' => 30, 'lost' => 18.6],
                ['metric' => 'hnr', 'label' => 'HNR+', 'goal' => 85, 'actual' => 81.4, 'points' => 17.57, 'max' => 20, 'lost' => 2.43],
                ['metric' => 'portal', 'label' => 'Portal', 'goal' => 90, 'actual' => 95, 'points' => 10, 'max' => 10, 'lost' => 0],
            ],
            'closing' => ['online' => $closingPenalty > 0 ? 1 : 0, 'store' => 0, 'penalty' => $closingPenalty],
        ]);
    }

    private function signInAs(int $id, string $name): User
    {
        return $this->fakeAuthServer(User::query()->create(['id' => $id, 'name' => $name, 'email' => "u{$id}@example.com"]));
    }

    private function submit(array $body, string $store = self::STORE)
    {
        return $this->post("/api/v1/stores/{$store}/incentive-disputes", $body, $this->headers());
    }

    private function assertRule($response, string $code): void
    {
        $response->assertStatus(422)->assertJsonPath('error.code', $code);
        $this->assertNotEmpty($response->json('message'));
    }

    public function test_submitting_a_dispute_copies_the_card_and_writes_the_event(): void
    {
        $response = $this->submit([
            'week_start' => '2026-12-01',
            'metrics' => ['labor', 'hnr', 'labor'],
            'explanation' => 'The schedule tool was down Tuesday.',
            'files' => [UploadedFile::fake()->image('schedule.jpg')],
            // Ignored: the submitter and the numbers come from the server.
            'submitted_by' => 90005,
            'snapshot' => ['labor' => ['lost' => 0]],
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.store_id', self::STORE)
            ->assertJsonPath('data.week_start', '2026-12-01')
            ->assertJsonPath('data.month', '2026-12')
            ->assertJsonPath('data.status', 'submitted')
            ->assertJsonPath('data.submitted_by_user_id', 90001)
            ->assertJsonPath('data.submitted_by_name', 'Rebecca Moore')
            ->assertJsonPath('data.items.0.metric', 'labor')
            ->assertJsonPath('data.items.0.label', 'Labor')
            ->assertJsonPath('data.items.0.snapshot.lost', 18.6)
            ->assertJsonPath('data.items.0.decision', null)
            ->assertJsonPath('data.items.1.metric', 'hnr')
            ->assertJsonPath('data.attachments.0.name', 'schedule.jpg');
        $this->assertCount(2, $response->json('data.items'));

        $dispute = IncDispute::query()->sole();
        $this->assertSame($dispute->id, $response->json('data.id'));
        $this->assertSame(90001, $dispute->submitted_by);
        $this->assertSame(1, $dispute->attachments()->count());

        $attachment = Attachment::query()->sole();
        Storage::disk('public')->assertExists($attachment->path);

        $event = ToolboxOutboxEvent::query()->sole();
        $this->assertSame('toolbox.v1.incentive.dispute.submitted', $event->subject);
        $this->assertSame([
            'dispute_id' => $dispute->id,
            'store_id' => self::STORE,
            'week_start' => '2026-12-01',
            'metrics' => ['labor', 'hnr'],
            'explanation' => 'The schedule tool was down Tuesday.',
            'attachments' => [['name' => 'schedule.jpg', 'url' => $attachment->url]],
            'submitted_by_user_id' => 90001,
            'submitted_at' => '2026-12-14T10:00:00+00:00',
        ], $event->payload['data']);

        // No "new dispute" notification from here: Data sends it.
        $this->assertSame(0, ToolboxOutboxEvent::query()->where('subject', 'like', 'notifications.%')->count());
    }

    public function test_the_snapshot_is_taken_from_the_published_card(): void
    {
        $this->submit([
            'week_start' => '2026-12-08',
            'metrics' => ['hnr', 'closing'],
            'explanation' => 'x',
            'snapshot' => ['hnr' => ['goal' => 1, 'actual' => 1, 'points' => 20, 'max' => 20, 'lost' => 99]],
            'lost' => 99,
        ])->assertCreated();

        $items = IncDisputeItem::query()->orderBy('id')->get()->keyBy('metric');
        $this->assertSame(['goal' => 85, 'actual' => 81.4, 'points' => 17.57, 'max' => 20, 'lost' => 2.43], $items['hnr']->snapshot);
        $this->assertSame(['online' => 1, 'store' => 0, 'lost' => 25], $items['closing']->snapshot);
    }

    public function test_a_week_not_published_for_this_store_is_refused(): void
    {
        $this->assertRule($this->submit(['week_start' => '2026-12-15', 'metrics' => ['labor'], 'explanation' => 'x']), 'WEEK_NOT_PUBLISHED');
        // Published, but for another store.
        $this->assertRule($this->submit(['week_start' => '2026-12-08', 'metrics' => ['labor'], 'explanation' => 'x'], '99002'), 'WEEK_NOT_PUBLISHED');
        $this->assertSame(0, IncDispute::query()->count());
        $this->assertSame(0, ToolboxOutboxEvent::query()->count());
    }

    public function test_a_week_of_a_locked_or_finalized_month_is_refused(): void
    {
        $this->assertRule($this->submit(['week_start' => '2026-11-24', 'metrics' => ['labor'], 'explanation' => 'x']), 'MONTH_LOCKED');

        IncMonth::query()->where('month', '2026-11')->update(['status' => 'finalized']);
        $this->assertRule($this->submit(['week_start' => '2026-11-24', 'metrics' => ['labor'], 'explanation' => 'x']), 'MONTH_LOCKED');

        $this->assertSame(0, IncDispute::query()->count());
    }

    public function test_a_week_no_month_contains_is_allowed(): void
    {
        $this->submit(['week_start' => '2026-10-27', 'metrics' => ['labor'], 'explanation' => 'x'])->assertCreated()
            ->assertJsonPath('data.month', null)
            ->assertJsonPath('data.open', true);
    }

    public function test_metric_rules(): void
    {
        $this->assertRule($this->submit(['week_start' => '2026-12-01', 'metrics' => [], 'explanation' => 'x']), 'NO_METRICS');
        $this->assertRule($this->submit(['week_start' => '2026-12-01', 'metrics' => ['speed'], 'explanation' => 'x']), 'UNKNOWN_METRIC');
        $this->assertRule($this->submit(['week_start' => '2026-12-01', 'metrics' => ['labor', 'portal'], 'explanation' => 'x']), 'METRIC_NOT_LOST');
        // No closing penalty that week.
        $this->assertRule($this->submit(['week_start' => '2026-12-01', 'metrics' => ['closing'], 'explanation' => 'x']), 'METRIC_NOT_LOST');

        $this->assertSame(0, IncDispute::query()->count());
        $this->assertSame(0, ToolboxOutboxEvent::query()->count());
    }

    public function test_a_metric_cannot_be_disputed_twice_for_the_same_store_and_week(): void
    {
        $first = $this->submit(['week_start' => '2026-12-01', 'metrics' => ['labor'], 'explanation' => 'x'])->assertCreated();

        $response = $this->submit(['week_start' => '2026-12-01', 'metrics' => ['hnr', 'labor'], 'explanation' => 'again']);
        $this->assertRule($response, 'METRIC_ALREADY_DISPUTED');
        $response->assertJsonPath('error.metric', 'labor')->assertJsonPath('error.dispute_id', $first->json('data.id'));

        // Another metric, another week, or another store is fine.
        $this->submit(['week_start' => '2026-12-01', 'metrics' => ['hnr'], 'explanation' => 'x'])->assertCreated();
        $this->submit(['week_start' => '2026-12-08', 'metrics' => ['labor'], 'explanation' => 'x'])->assertCreated();
        $this->submit(['week_start' => '2026-12-01', 'metrics' => ['labor'], 'explanation' => 'x'], '99002')->assertCreated();

        $this->assertSame(4, IncDispute::query()->count());
    }

    public function test_the_shape_is_validated(): void
    {
        $this->submit(['week_start' => '01/12/2026', 'metrics' => ['labor'], 'explanation' => 'x'])
            ->assertStatus(422)->assertJsonValidationErrors('week_start');
        $this->submit(['week_start' => '2026-12-01', 'metrics' => ['labor']])
            ->assertStatus(422)->assertJsonValidationErrors('explanation');
        $this->submit(['week_start' => '2026-12-01', 'metrics' => ['labor'], 'explanation' => 'x', 'files' => [UploadedFile::fake()->create('x.html', 1, 'text/html')]])
            ->assertStatus(422)->assertJsonValidationErrors('files.0');
    }

    public function test_the_weeks_endpoint_builds_the_form(): void
    {
        $this->submit(['week_start' => '2026-12-01', 'metrics' => ['labor'], 'explanation' => 'x'])->assertCreated();
        $disputeId = IncDispute::query()->value('id');

        $response = $this->getJson('/api/v1/stores/'.self::STORE.'/incentive-weeks', $this->headers())->assertOk();

        $this->assertSame(['2026-12-08', '2026-12-01', '2026-11-24', '2026-10-27'], array_column($response->json('data'), 'week_start'));
        $response->assertJsonPath('store_id', self::STORE)
            ->assertJsonPath('data.0.open', true)
            ->assertJsonPath('data.0.version', 2)
            ->assertJsonPath('data.0.month', '2026-12')
            ->assertJsonPath('data.0.closing.penalty', 25)
            ->assertJsonPath('data.0.closing.can_dispute', true)
            ->assertJsonPath('data.1.lines.0.metric', 'labor')
            ->assertJsonPath('data.1.lines.0.disputed_by', $disputeId)
            ->assertJsonPath('data.1.lines.0.can_dispute', false)
            ->assertJsonPath('data.1.lines.1.can_dispute', true)   // hnr
            ->assertJsonPath('data.1.lines.2.can_dispute', false)  // portal lost nothing
            ->assertJsonPath('data.2.open', false)
            ->assertJsonPath('data.2.month_status', 'locked')
            ->assertJsonPath('data.2.lines.0.can_dispute', false)
            ->assertJsonPath('data.3.month', null)
            ->assertJsonPath('data.3.open', true);
    }

    public function test_list_and_show(): void
    {
        $a = $this->submit(['week_start' => '2026-12-01', 'metrics' => ['labor'], 'explanation' => 'first'])->json('data.id');
        $this->travel(1)->minutes();
        $b = $this->submit(['week_start' => '2026-10-27', 'metrics' => ['hnr'], 'explanation' => 'second'])->json('data.id');
        $other = $this->submit(['week_start' => '2026-12-01', 'metrics' => ['labor'], 'explanation' => 'x'], '99002')->json('data.id');

        // Data decided one line.
        IncDisputeItem::query()->where('dispute_id', $a)->update([
            'category' => 'pne_maintenance', 'percent' => 50, 'points_returned' => 9.3, 'decided_at' => now(),
        ]);
        IncDispute::query()->whereKey($a)->update(['status' => 'decided']);

        $list = $this->getJson('/api/v1/stores/'.self::STORE.'/incentive-disputes', $this->headers())->assertOk();
        $this->assertSame([$b, $a], array_column($list->json('data'), 'id'));

        $december = $this->getJson('/api/v1/stores/'.self::STORE.'/incentive-disputes?month=2026-12', $this->headers())->assertOk();
        $this->assertSame([$a], array_column($december->json('data'), 'id'));
        $december->assertJsonPath('month', '2026-12')
            ->assertJsonPath('data.0.status', 'decided')
            ->assertJsonPath('data.0.points_returned', 9.3)
            ->assertJsonPath('data.0.items.0.decision.category', 'pne_maintenance')
            ->assertJsonPath('data.0.items.0.decision.approved', true)
            ->assertJsonPath('data.0.items.0.decision.percent', 50)
            ->assertJsonPath('data.0.items.0.decision.points_returned', 9.3);

        // October has no month row: its calendar month.
        $october = $this->getJson('/api/v1/stores/'.self::STORE.'/incentive-disputes?month=2026-10', $this->headers())->assertOk();
        $this->assertSame([$b], array_column($october->json('data'), 'id'));

        $this->getJson('/api/v1/stores/'.self::STORE.'/incentive-disputes?month=2026-13', $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('month');

        $this->getJson('/api/v1/stores/'.self::STORE."/incentive-disputes/{$b}", $this->headers())->assertOk()
            ->assertJsonPath('data.id', $b)
            ->assertJsonPath('data.explanation', 'second')
            ->assertJsonPath('data.items.0.metric', 'hnr')
            ->assertJsonPath('data.items.0.label', 'HNR+');

        // Another store's dispute, or none at all: 404.
        $this->getJson('/api/v1/stores/'.self::STORE."/incentive-disputes/{$other}", $this->headers())
            ->assertNotFound()->assertJsonPath('error.code', 'DISPUTE_NOT_FOUND');
        $this->getJson('/api/v1/stores/'.self::STORE.'/incentive-disputes/999999', $this->headers())
            ->assertNotFound()->assertJsonPath('error.code', 'DISPUTE_NOT_FOUND');
    }

    public function test_files_can_be_added_later_while_the_month_is_open(): void
    {
        $id = $this->submit(['week_start' => '2026-12-01', 'metrics' => ['labor'], 'explanation' => 'x'])->json('data.id');
        ToolboxOutboxEvent::query()->delete();

        $response = $this->post('/api/v1/stores/'.self::STORE."/incentive-disputes/{$id}/attachments", [
            'files' => [UploadedFile::fake()->image('a.jpg'), UploadedFile::fake()->createWithContent('b.txt', 'note')],
        ], $this->headers());

        $response->assertCreated()->assertJsonPath('data.id', $id);
        $this->assertSame(['a.jpg', 'b.txt'], array_column($response->json('data.attachments'), 'name'));

        $events = ToolboxOutboxEvent::query()->orderBy('id')->get();
        $this->assertCount(2, $events);
        $this->assertSame('toolbox.v1.incentive.dispute.attachment_added', $events[0]->subject);
        $first = Attachment::query()->orderBy('id')->first();
        $this->assertSame(['dispute_id' => $id, 'attachment' => ['name' => 'a.jpg', 'url' => $first->url]], $events[0]->payload['data']);
        $this->assertSame('b.txt', $events[1]->payload['data']['attachment']['name']);
        $this->assertSame(90001, $first->created_by);
    }

    public function test_files_cannot_be_added_once_the_month_is_locked_or_to_another_stores_dispute(): void
    {
        $id = $this->submit(['week_start' => '2026-12-01', 'metrics' => ['labor'], 'explanation' => 'x'])->json('data.id');
        ToolboxOutboxEvent::query()->delete();

        $this->post('/api/v1/stores/99002/incentive-disputes/'.$id.'/attachments', [
            'files' => [UploadedFile::fake()->image('a.jpg')],
        ], $this->headers())->assertNotFound()->assertJsonPath('error.code', 'DISPUTE_NOT_FOUND');

        IncMonth::query()->where('month', '2026-12')->update(['status' => 'locked']);

        $this->assertRule($this->post('/api/v1/stores/'.self::STORE."/incentive-disputes/{$id}/attachments", [
            'files' => [UploadedFile::fake()->image('a.jpg')],
        ], $this->headers()), 'MONTH_LOCKED');

        $this->assertSame(0, Attachment::query()->count());
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertSame(0, ToolboxOutboxEvent::query()->count());
    }

    public function test_a_refused_submission_leaves_no_file_behind(): void
    {
        $this->assertRule($this->submit([
            'week_start' => '2026-11-24', 'metrics' => ['labor'], 'explanation' => 'x',
            'files' => [UploadedFile::fake()->image('a.jpg')],
        ]), 'MONTH_LOCKED');

        $this->assertSame(0, Attachment::query()->count());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_pizzasys_decides_who_may_call(): void
    {
        $this->tokenAuthorized = false;

        $this->getJson('/api/v1/stores/'.self::STORE.'/incentive-weeks', $this->headers())->assertForbidden();
        $this->submit(['week_start' => '2026-12-01', 'metrics' => ['labor'], 'explanation' => 'x'])->assertForbidden();
    }
}
