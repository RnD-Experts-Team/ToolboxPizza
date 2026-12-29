<?php

namespace Tests\Feature\EventConsume;

use App\Models\Store;
use App\Models\User;
use App\Models\UserStoreRole;
use App\Services\EventConsume\Handlers\UserStoreRoleAssignedHandler;
use App\Services\EventConsume\Handlers\UserStoreRoleBulkAssignedHandler;
use App\Services\EventConsume\Handlers\UserStoreRoleRemovedHandler;
use App\Services\EventConsume\Handlers\UserStoreRoleToggledHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Which stores a user can reach. This is what ticket routing consults to decide
 * whether a store-scoped assignee actually receives a ticket, so a bug here is
 * silent: the person is simply never on the list.
 */
class UserStoreRoleReplicationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        User::query()->create(['id' => 9, 'name' => 'Dana', 'email' => 'dana@example.com']);

        // Stores replicate with pizzasys' own ids.
        Store::query()->create(['id' => 42, 'store_number' => '03795-00001', 'name' => 'Downtown']);
        Store::query()->create(['id' => 43, 'store_number' => '03795-00002', 'name' => 'Uptown']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function assignment(array $overrides = []): array
    {
        return array_merge([
            'id' => 5001,
            'user_id' => 9,
            'role_id' => 3,
            'role_name' => 'hiring_manager',
            'store_id' => 42,               // pizzasys' store pk - what we store
            'store_lc_id' => '03795-00001', // the code of that store
            'is_active' => true,
        ], $overrides);
    }

    /** user_store_roles.store_id is a foreign key to stores.id. */
    public function test_an_assignment_stores_the_store_pk(): void
    {
        app(UserStoreRoleAssignedHandler::class)->handle(['data' => ['assignment' => $this->assignment()]]);

        $this->assertDatabaseHas('user_store_roles', [
            'id' => 5001,
            'user_id' => 9,
            'store_id' => 42,
            'role_name' => 'hiring_manager',
            'active' => true,
        ]);
    }

    public function test_an_assignment_without_a_store_is_stored_as_every_store(): void
    {
        app(UserStoreRoleAssignedHandler::class)->handle([
            'data' => ['assignment' => $this->assignment(['store_id' => null, 'store_lc_id' => null])],
        ]);

        $this->assertDatabaseHas('user_store_roles', ['id' => 5001, 'store_id' => null]);
    }

    public function test_a_pk_we_do_not_have_falls_back_to_the_code(): void
    {
        app(UserStoreRoleAssignedHandler::class)->handle([
            'data' => ['assignment' => $this->assignment(['store_id' => 777, 'store_lc_id' => '03795-00002'])],
        ]);

        $this->assertDatabaseHas('user_store_roles', ['id' => 5001, 'store_id' => 43]);
    }

    public function test_only_a_code_is_enough(): void
    {
        app(UserStoreRoleAssignedHandler::class)->handle([
            'data' => ['assignment' => $this->assignment(['store_id' => null, 'store_lc_id' => '03795-00002'])],
        ]);

        $this->assertDatabaseHas('user_store_roles', ['id' => 5001, 'store_id' => 43]);
    }

    /**
     * A grant naming a store we do not have yet is retried later - never saved
     * as NULL, which would be every store.
     */
    public function test_a_grant_for_an_unsynced_store_is_rejected_never_widened(): void
    {
        try {
            app(UserStoreRoleAssignedHandler::class)->handle([
                'data' => ['assignment' => $this->assignment(['store_id' => 777, 'store_lc_id' => '03795-77777'])],
            ]);
            $this->fail('expected the grant to be rejected');
        } catch (\Exception $e) {
            $this->assertStringContainsString('not synced yet', $e->getMessage());
        }

        $this->assertDatabaseCount('user_store_roles', 0);
    }

    public function test_a_grant_at_a_soft_deleted_store_is_kept(): void
    {
        Store::query()->whereKey(43)->delete();

        app(UserStoreRoleAssignedHandler::class)->handle([
            'data' => ['assignment' => $this->assignment(['store_id' => 43, 'store_lc_id' => '03795-00002'])],
        ]);

        $this->assertDatabaseHas('user_store_roles', ['id' => 5001, 'store_id' => 43]);
    }

    public function test_an_assignment_without_a_role_name_falls_back_to_the_role_id(): void
    {
        app(UserStoreRoleAssignedHandler::class)->handle([
            'data' => ['assignment' => $this->assignment(['role_name' => null])],
        ]);

        $this->assertDatabaseHas('user_store_roles', ['id' => 5001, 'role_name' => 'role_id_3']);
    }

    public function test_replaying_an_assignment_is_idempotent(): void
    {
        $event = ['data' => ['assignment' => $this->assignment()]];

        app(UserStoreRoleAssignedHandler::class)->handle($event);
        app(UserStoreRoleAssignedHandler::class)->handle($event);

        $this->assertSame(1, UserStoreRole::query()->count());
    }

    public function test_an_assignment_for_an_unsynced_user_is_rejected(): void
    {
        $this->expectExceptionMessage('not synced yet');

        app(UserStoreRoleAssignedHandler::class)->handle([
            'data' => ['assignment' => $this->assignment(['user_id' => 999])],
        ]);
    }

    /**
     * THE BUG THIS FIX EXISTS FOR.
     *
     * pizzasys emits one user_id at data.user_id and rows that do not repeat it.
     * NotificationsPizza forwards each row untouched to the single handler,
     * which then cannot find a user_id and throws - so every bulk assignment in
     * the estate currently fails outright.
     */
    public function test_a_bulk_assignment_takes_the_user_id_from_the_envelope(): void
    {
        app(UserStoreRoleBulkAssignedHandler::class)->handle([
            'data' => [
                'user_id' => 9,
                'count' => 2,
                'assignments' => [
                    // Note: no user_id on the rows. This is pizzasys' real shape.
                    ['id' => 6001, 'role_id' => 3, 'role_name' => 'hiring_manager', 'store_id' => 42, 'store_lc_id' => '03795-00001', 'is_active' => true],
                    ['id' => 6002, 'role_id' => 3, 'role_name' => 'hiring_manager', 'store_id' => 43, 'store_lc_id' => '03795-00002', 'is_active' => true],
                ],
            ],
        ]);

        $this->assertSame(2, UserStoreRole::query()->where('user_id', 9)->count());
        $this->assertDatabaseHas('user_store_roles', ['id' => 6001, 'store_id' => 42]);
        $this->assertDatabaseHas('user_store_roles', ['id' => 6002, 'store_id' => 43]);
    }

    public function test_a_bulk_assignment_without_a_user_id_is_rejected(): void
    {
        $this->expectExceptionMessage('missing/invalid data.user_id');

        app(UserStoreRoleBulkAssignedHandler::class)->handle([
            'data' => ['assignments' => [['id' => 6001, 'role_id' => 3]]],
        ]);
    }

    public function test_toggling_flips_the_active_flag(): void
    {
        app(UserStoreRoleAssignedHandler::class)->handle(['data' => ['assignment' => $this->assignment()]]);

        app(UserStoreRoleToggledHandler::class)->handle([
            'data' => ['assignment_id' => 5001, 'after_is_active' => false],
        ]);

        $this->assertDatabaseHas('user_store_roles', ['id' => 5001, 'active' => false]);
    }

    public function test_removal_deletes_by_assignment_id(): void
    {
        app(UserStoreRoleAssignedHandler::class)->handle(['data' => ['assignment' => $this->assignment()]]);

        app(UserStoreRoleRemovedHandler::class)->handle(['data' => ['assignment_id' => 5001]]);

        $this->assertDatabaseCount('user_store_roles', 0);
    }

    public function test_removing_an_already_removed_assignment_succeeds(): void
    {
        app(UserStoreRoleRemovedHandler::class)->handle(['data' => ['assignment_id' => 5001]]);

        $this->assertDatabaseCount('user_store_roles', 0);
    }

    /**
     * The estate's copy carries a fallback targeting (user_id, role_id,
     * store_id). This table has no role_id, so it could only guess. A branch
     * that looks like cleanup and may not be is worse than no branch.
     */
    public function test_removal_without_an_assignment_id_is_rejected_rather_than_silently_matching_nothing(): void
    {
        $this->expectExceptionMessage('missing/invalid assignment_id');

        app(UserStoreRoleRemovedHandler::class)->handle([
            'data' => ['user_id' => 9, 'role_id' => 3, 'store_id' => 42],
        ]);
    }

    public function test_the_covering_store_scope_accepts_the_store_and_every_store(): void
    {
        UserStoreRole::query()->create(['id' => 1, 'user_id' => 9, 'store_id' => 42, 'role_name' => 'r', 'active' => true]);
        UserStoreRole::query()->create(['id' => 3, 'user_id' => 9, 'store_id' => null, 'role_name' => 'r3', 'active' => true]);
        UserStoreRole::query()->create(['id' => 4, 'user_id' => 9, 'store_id' => 43, 'role_name' => 'r4', 'active' => true]);

        $ids = UserStoreRole::query()->coveringStore(42)->pluck('id')->all();

        $this->assertEqualsCanonicalizing([1, 3], $ids);
    }

    public function test_a_grant_cannot_name_a_store_that_does_not_exist(): void
    {
        $this->expectException(\Illuminate\Database\QueryException::class);

        UserStoreRole::query()->create(['id' => 1, 'user_id' => 9, 'store_id' => 999, 'role_name' => 'r', 'active' => true]);
    }
}
