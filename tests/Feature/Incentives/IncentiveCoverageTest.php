<?php

namespace Tests\Feature\Incentives;

use App\Models\IncCoverage;
use App\Models\IncMonth;
use App\Models\IncPerson;
use App\Models\ToolboxOutboxEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * Coverages: the person who went and covered records it. Runs through the real
 * auth middleware (FakesAuthServer stands in for pizzasys).
 *
 * "Today" is Monday 2026-12-14. December's weeks start 12-01, 12-08, 12-15,
 * 12-22 (open); November's 11-03 .. 11-24 (locked). October has no row.
 */
class IncentiveCoverageTest extends TestCase
{
    use FakesAuthServer, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-14 10:00:00');

        foreach ([
            [90001, 'Rebecca Moore', 'Store Manager', 3, '2024-03-01', true],
            [90002, 'Nadia Hassan', 'Store Manager', 3, '2023-09-15', true],
            [90003, 'Omar Khalil', 'Store Manager', 2, '2025-01-10', true],
            [90004, 'Sara Lopez', 'Doubler', 2, '2024-06-01', true],
            [90005, 'Jack Turner', 'Senior', 3, null, true],
            [90006, 'Ali New', 'Store Manager', 2, '2026-12-01', true],
            [90007, 'Gone Person', 'Store Manager', 2, '2020-01-01', false],
        ] as [$id, $name, $position, $shift, $start, $active]) {
            IncPerson::query()->create([
                'user_id' => $id, 'name' => $name, 'position' => $position,
                'shift' => $shift, 'start_date' => $start, 'active' => $active,
            ]);
        }

        IncMonth::query()->create(['month' => '2026-12', 'status' => 'open', 'weeks' => IncMonth::majorityWeeksFor('2026-12')]);
        IncMonth::query()->create(['month' => '2026-11', 'status' => 'locked', 'weeks' => IncMonth::majorityWeeksFor('2026-11')]);
    }

    private function signInAs(int $id, string $name = 'Someone'): User
    {
        return $this->fakeAuthServer(User::query()->create(['id' => $id, 'name' => $name, 'email' => "u{$id}@example.com"]));
    }

    private function record(array $body)
    {
        return $this->postJson('/api/v1/incentive-coverages', $body, $this->headers());
    }

    private function assertRule($response, string $code): void
    {
        $response->assertStatus(422)->assertJsonPath('error.code', $code);
        $this->assertNotEmpty($response->json('message'));
        $this->assertSame(0, IncCoverage::withTrashed()->count());
        $this->assertSame(0, ToolboxOutboxEvent::query()->count());
    }

    public function test_the_month_weeks_follow_the_majority_rule(): void
    {
        $this->assertSame(['2026-12-01', '2026-12-08', '2026-12-15', '2026-12-22'], IncMonth::majorityWeeksFor('2026-12'));
        $this->assertSame(['2026-11-03', '2026-11-10', '2026-11-17', '2026-11-24'], IncMonth::majorityWeeksFor('2026-11'));
        // 2026-12-29's Friday is Jan 1, so that week is January's.
        $this->assertSame('2026-12-29', IncMonth::majorityWeeksFor('2027-01')[0]);
    }

    public function test_recording_a_coverage_uses_the_caller_as_coverer_and_writes_the_events(): void
    {
        $this->signInAs(90002, 'Nadia Hassan');

        $response = $this->record([
            'date' => '2026-12-03',
            'absent_user_id' => 90001,
            'note' => 'Covered the close.',
            'covered_by_user_id' => 90005, // ignored: the coverer is the token's user
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.date', '2026-12-03')
            ->assertJsonPath('data.absent_user_id', 90001)
            ->assertJsonPath('data.absent_name', 'Rebecca Moore')
            ->assertJsonPath('data.covered_by_user_id', 90002)
            ->assertJsonPath('data.covered_by_name', 'Nadia Hassan')
            ->assertJsonPath('data.note', 'Covered the close.')
            ->assertJsonPath('data.deleted', false);

        $this->assertDatabaseHas('inc_coverages', [
            'absent_user_id' => 90001,
            'covered_by_user_id' => 90002,
            'note' => 'Covered the close.',
        ]);
        $coverage = IncCoverage::query()->sole();

        $event = ToolboxOutboxEvent::query()->where('subject', 'toolbox.v1.incentive.coverage.recorded')->sole();
        $this->assertSame([
            'coverage_id' => $coverage->id,
            'date' => '2026-12-03',
            'absent_user_id' => 90001,
            'covered_by_user_id' => 90002,
            'note' => 'Covered the close.',
            'recorded_at' => '2026-12-14T10:00:00+00:00',
        ], $event->payload['data']);

        $notification = ToolboxOutboxEvent::query()->where('subject', 'notifications.v1.notification.send')->sole();
        $this->assertSame(90001, $notification->payload['data']['users'][0]['id']);
        $this->assertCount(1, $notification->payload['data']['users']);
        $this->assertSame(
            'Nadia Hassan recorded that they covered for you on 2026-12-03',
            $notification->payload['data']['users'][0]['data']['body'],
        );
    }

    public function test_a_new_hire_cannot_cover_in_their_first_month(): void
    {
        $this->signInAs(90006, 'Ali New');

        $this->assertRule($this->record(['date' => '2026-12-10', 'absent_user_id' => 90001]), 'COVERER_FIRST_MONTH');
    }

    public function test_a_null_start_date_may_cover(): void
    {
        $this->signInAs(90005, 'Jack Turner');

        $this->record(['date' => '2026-12-10', 'absent_user_id' => 90001])->assertCreated();
    }

    public function test_a_caller_not_on_the_people_list_cannot_cover(): void
    {
        $this->signInAs(4242);

        $this->assertRule($this->record(['date' => '2026-12-10', 'absent_user_id' => 90001]), 'COVERER_NOT_IN_PEOPLE');
    }

    public function test_an_inactive_caller_cannot_cover(): void
    {
        $this->signInAs(90007);

        $this->assertRule($this->record(['date' => '2026-12-10', 'absent_user_id' => 90001]), 'COVERER_INACTIVE');
    }

    public function test_the_absent_person_cannot_be_the_caller(): void
    {
        $this->signInAs(90002);

        $this->assertRule($this->record(['date' => '2026-12-10', 'absent_user_id' => 90002]), 'ABSENT_IS_SELF');
    }

    public function test_the_absent_person_must_be_on_the_people_list_and_active(): void
    {
        $this->signInAs(90002);

        $this->assertRule($this->record(['date' => '2026-12-10', 'absent_user_id' => 12345]), 'ABSENT_NOT_IN_PEOPLE');
        $this->assertRule($this->record(['date' => '2026-12-10', 'absent_user_id' => 90007]), 'ABSENT_INACTIVE');
    }

    public function test_a_future_date_is_rejected(): void
    {
        $this->signInAs(90002);

        $this->assertRule($this->record(['date' => '2026-12-15', 'absent_user_id' => 90001]), 'DATE_IN_FUTURE');
    }

    public function test_a_date_in_a_locked_month_is_rejected(): void
    {
        $this->signInAs(90002);

        $this->assertRule($this->record(['date' => '2026-11-20', 'absent_user_id' => 90001]), 'MONTH_NOT_OPEN');
    }

    public function test_a_date_outside_every_month_is_rejected(): void
    {
        $this->signInAs(90002);

        $this->assertRule($this->record(['date' => '2026-10-05', 'absent_user_id' => 90001]), 'MONTH_NOT_FOUND');
    }

    public function test_a_malformed_body_is_a_validation_error(): void
    {
        $this->signInAs(90002);

        $this->record(['date' => '03/12/2026'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['date', 'absent_user_id']);
    }

    public function test_a_duplicate_is_rejected_but_a_deleted_one_does_not_block(): void
    {
        $this->signInAs(90002);

        $this->record(['date' => '2026-12-03', 'absent_user_id' => 90001])->assertCreated();
        $this->record(['date' => '2026-12-03', 'absent_user_id' => 90001])
            ->assertStatus(422)->assertJsonPath('error.code', 'COVERAGE_DUPLICATE');

        $id = IncCoverage::query()->sole()->id;
        $this->deleteJson("/api/v1/incentive-coverages/{$id}", ['reason' => 'Wrong person'], $this->headers())->assertOk();

        $this->record(['date' => '2026-12-03', 'absent_user_id' => 90001])->assertCreated();
        $this->assertSame(2, IncCoverage::withTrashed()->count());
    }

    public function test_two_coverers_may_cover_the_same_person_on_the_same_day(): void
    {
        IncCoverage::query()->forceCreate(['date' => '2026-12-03', 'absent_user_id' => 90001, 'covered_by_user_id' => 90003]);
        $this->signInAs(90002);

        $this->record(['date' => '2026-12-03', 'absent_user_id' => 90001])->assertCreated();
        $this->assertSame(2, IncCoverage::query()->where('date', '2026-12-03')->count());
    }

    public function test_the_people_list_is_active_people_without_the_caller(): void
    {
        $this->signInAs(90002);

        $response = $this->getJson('/api/v1/incentive-people', $this->headers())->assertOk();

        $ids = array_column($response->json('data'), 'user_id');
        $this->assertSame([90006, 90005, 90003, 90001, 90004], $ids); // by name
        $response->assertJsonPath('data.3', [
            'user_id' => 90001, 'name' => 'Rebecca Moore', 'position' => 'Store Manager', 'shift' => 3,
        ]);
    }

    public function test_mine_flags_my_role_and_hides_deleted_rows(): void
    {
        IncCoverage::query()->forceCreate(['date' => '2026-12-02', 'absent_user_id' => 90001, 'covered_by_user_id' => 90002]);
        IncCoverage::query()->forceCreate(['date' => '2026-12-04', 'absent_user_id' => 90002, 'covered_by_user_id' => 90003]);
        IncCoverage::query()->forceCreate(['date' => '2026-12-05', 'absent_user_id' => 90004, 'covered_by_user_id' => 90003]);
        IncCoverage::query()->forceCreate(['date' => '2026-12-07', 'absent_user_id' => 90004, 'covered_by_user_id' => 90002, 'deleted_at' => now()]);
        IncCoverage::query()->forceCreate(['date' => '2026-11-10', 'absent_user_id' => 90001, 'covered_by_user_id' => 90002]);
        $this->signInAs(90002);

        $response = $this->getJson('/api/v1/incentive-coverages/mine?month=2026-12', $this->headers())->assertOk();

        $response->assertJsonPath('month', '2026-12')
            ->assertJsonPath('month_status', 'open')
            ->assertJsonPath('from', '2026-12-01')
            ->assertJsonPath('to', '2026-12-28')
            ->assertJsonPath('summary', ['covered' => 1, 'was_covered' => 1])
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.role', 'covered')
            ->assertJsonPath('data.0.absent_name', 'Rebecca Moore')
            ->assertJsonPath('data.1.role', 'was_covered')
            ->assertJsonPath('data.1.covered_by_name', 'Omar Khalil');
    }

    public function test_the_month_list_has_everyone_including_deleted_rows(): void
    {
        IncCoverage::query()->forceCreate(['date' => '2026-12-02', 'absent_user_id' => 90001, 'covered_by_user_id' => 90002]);
        IncCoverage::query()->forceCreate([
            'date' => '2026-12-05', 'absent_user_id' => 90004, 'covered_by_user_id' => 90003,
            'deleted_at' => now(), 'deleted_reason' => 'Mistake', 'deleted_by_user_id' => 90003,
        ]);
        IncCoverage::query()->forceCreate(['date' => '2026-11-10', 'absent_user_id' => 90001, 'covered_by_user_id' => 90002]);
        $this->signInAs(90005);

        $this->getJson('/api/v1/incentive-coverages?month=2026-12', $this->headers())->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.deleted', false)
            ->assertJsonPath('data.0.covered_by_name', 'Nadia Hassan')
            ->assertJsonPath('data.1.deleted', true)
            ->assertJsonPath('data.1.deleted_reason', 'Mistake')
            ->assertJsonPath('data.1.deleted_by_name', 'Omar Khalil')
            ->assertJsonPath('data.1.absent_name', 'Sara Lopez');

        $this->getJson('/api/v1/incentive-coverages?month=2026-11', $this->headers())->assertOk()
            ->assertJsonPath('month_status', 'locked')
            ->assertJsonCount(1, 'data');

        $this->getJson('/api/v1/incentive-coverages?month=December', $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors(['month']);
    }

    public function test_deleting_needs_a_reason_and_soft_deletes_with_an_event(): void
    {
        $coverage = IncCoverage::query()->forceCreate(['date' => '2026-12-02', 'absent_user_id' => 90001, 'covered_by_user_id' => 90002]);
        $this->signInAs(90002);

        $this->deleteJson("/api/v1/incentive-coverages/{$coverage->id}", [], $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors(['reason']);
        $this->assertNull($coverage->fresh()->deleted_at);

        $this->deleteJson("/api/v1/incentive-coverages/{$coverage->id}", ['reason' => 'Recorded the wrong day'], $this->headers())
            ->assertOk()
            ->assertJsonPath('data.deleted', true)
            ->assertJsonPath('data.deleted_reason', 'Recorded the wrong day')
            ->assertJsonPath('data.deleted_by_user_id', 90002);

        $this->assertSoftDeleted('inc_coverages', ['id' => $coverage->id, 'deleted_by_user_id' => 90002]);

        $event = ToolboxOutboxEvent::query()->where('subject', 'toolbox.v1.incentive.coverage.deleted')->sole();
        $this->assertSame([
            'coverage_id' => $coverage->id,
            'reason' => 'Recorded the wrong day',
            'deleted_by_user_id' => 90002,
            'deleted_at' => '2026-12-14T10:00:00+00:00',
        ], $event->payload['data']);

        $this->deleteJson("/api/v1/incentive-coverages/{$coverage->id}", ['reason' => 'again'], $this->headers())
            ->assertStatus(422)->assertJsonPath('error.code', 'COVERAGE_ALREADY_DELETED');
    }

    public function test_deleting_in_a_closed_month_is_rejected(): void
    {
        $coverage = IncCoverage::query()->forceCreate(['date' => '2026-11-10', 'absent_user_id' => 90001, 'covered_by_user_id' => 90002]);
        $this->signInAs(90002);

        $this->deleteJson("/api/v1/incentive-coverages/{$coverage->id}", ['reason' => 'Mistake'], $this->headers())
            ->assertStatus(422)->assertJsonPath('error.code', 'MONTH_NOT_OPEN');
        $this->assertNull($coverage->fresh()->deleted_at);
        $this->assertSame(0, ToolboxOutboxEvent::query()->count());
    }

    public function test_deleting_an_unknown_coverage_is_a_404(): void
    {
        $this->signInAs(90002);

        $this->deleteJson('/api/v1/incentive-coverages/999', ['reason' => 'x'], $this->headers())->assertNotFound();
    }

    public function test_the_routes_go_through_the_auth_server(): void
    {
        $this->signInAs(90002);
        $this->tokenAuthorized = false;

        $this->getJson('/api/v1/incentive-people', $this->headers())->assertForbidden();
        $this->record(['date' => '2026-12-03', 'absent_user_id' => 90001])->assertForbidden();
        $this->assertSame(0, IncCoverage::query()->count());
    }

    public function test_a_page_opened_from_a_file_may_call_the_api(): void
    {
        // A file:// page sends Origin: null. Laravel's default CORS config
        // (api/*, any origin, no credentials) answers with a wildcard.
        $this->call('OPTIONS', '/api/v1/incentive-coverages', [], [], [], [
            'HTTP_ORIGIN' => 'null',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
            'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization,content-type',
        ])->assertNoContent()->assertHeader('Access-Control-Allow-Origin', '*');
    }
}
