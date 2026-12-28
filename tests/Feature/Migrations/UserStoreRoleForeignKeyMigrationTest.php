<?php

namespace Tests\Feature\Migrations;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The store_id → stores.id migration on data in the OLD shape (codes, 'all',
 * NULL, store pks saved by mistake, rows naming no store). The migration is
 * rolled back first, so the table is exactly what production has today.
 *
 * What must hold on a real `migrate`: no row is lost, nobody's access widens,
 * and down() gives every row back as it was.
 */
class UserStoreRoleForeignKeyMigrationTest extends TestCase
{
    use DatabaseMigrations;

    private const FILE = '2026_12_22_000001_make_user_store_roles_store_id_a_foreign_key.php';

    private Migration $migration;

    protected function setUp(): void
    {
        parent::setUp();

        $this->migration = require database_path('migrations/'.self::FILE);
        $this->migration->down();

        DB::table('stores')->insert([
            ['id' => 1, 'store_number' => '03795-00001', 'name' => 'Chatterton', 'created_at' => now(), 'updated_at' => now(), 'deleted_at' => null],
            ['id' => 2, 'store_number' => '03795-00002', 'name' => 'Hudson', 'created_at' => now(), 'updated_at' => now(), 'deleted_at' => null],
            ['id' => 24, 'store_number' => '03795-00024', 'name' => 'Muscatine', 'created_at' => now(), 'updated_at' => now(), 'deleted_at' => null],
            ['id' => 30, 'store_number' => '03795-00030', 'name' => 'Geneva', 'created_at' => now(), 'updated_at' => now(), 'deleted_at' => now()],
            ['id' => 99, 'store_number' => 'other', 'name' => 'Other', 'created_at' => now(), 'updated_at' => now(), 'deleted_at' => null],
        ]);

        foreach ([101, 102, 103, 104, 105, 106, 107, 108] as $id) {
            DB::table('users')->insert(['id' => $id, 'name' => "User {$id}", 'email' => "u{$id}@example.com"]);
        }
    }

    /** @param  array<int, array{0: int, 1: int, 2: ?string, 3: string}>  $rows  id, user, old store_id, role */
    private function seedGrants(array $rows): void
    {
        foreach ($rows as [$id, $user, $store, $role]) {
            DB::table('user_store_roles')->insert([
                'id' => $id, 'user_id' => $user, 'store_id' => $store, 'role_name' => $role,
                'active' => true, 'meta' => null, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function storeIdOf(int $grantId): mixed
    {
        return DB::table('user_store_roles')->where('id', $grantId)->value('store_id');
    }

    public function test_before_the_migration_the_table_holds_codes(): void
    {
        $this->seedGrants([[1, 101, '03795-00001', 'crew']]);

        $this->assertSame('03795-00001', $this->storeIdOf(1));
    }

    public function test_a_code_becomes_its_stores_id(): void
    {
        $this->seedGrants([[1, 101, '03795-00001', 'crew'], [2, 102, 'other', 'crew']]);

        $this->migration->up();

        $this->assertSame(1, (int) $this->storeIdOf(1));
        $this->assertSame(99, (int) $this->storeIdOf(2));
    }

    public function test_all_and_null_both_become_null_every_store(): void
    {
        $this->seedGrants([[1, 101, 'all', 'crew'], [2, 102, null, 'crew']]);

        $this->migration->up();

        $this->assertNull($this->storeIdOf(1));
        $this->assertNull($this->storeIdOf(2));
    }

    public function test_a_store_pk_saved_by_mistake_keeps_that_store(): void
    {
        $this->seedGrants([[1, 101, '24', 'Store Manager']]);

        $this->migration->up();

        $this->assertSame(24, (int) $this->storeIdOf(1));
    }

    public function test_a_grant_at_a_soft_deleted_store_is_kept(): void
    {
        $this->seedGrants([[1, 101, '03795-00030', 'crew']]);

        $this->migration->up();

        $this->assertSame(30, (int) $this->storeIdOf(1));
    }

    public function test_a_row_naming_no_store_is_moved_out_and_never_becomes_every_store(): void
    {
        $this->seedGrants([[1, 101, '999', 'crew'], [2, 102, '03795-99999', 'crew'], [3, 103, '03795-00001', 'crew']]);

        $this->migration->up();

        $this->assertDatabaseMissing('user_store_roles', ['id' => 1]);
        $this->assertDatabaseMissing('user_store_roles', ['id' => 2]);
        $this->assertDatabaseHas('user_store_roles_unmatched', ['id' => 1, 'store_id' => '999', 'reason' => 'no_store']);
        $this->assertDatabaseHas('user_store_roles_unmatched', ['id' => 2, 'store_id' => '03795-99999', 'reason' => 'no_store']);
        $this->assertSame(0, DB::table('user_store_roles')->whereNull('store_id')->count());
    }

    public function test_a_number_duplicating_a_code_for_the_same_store_gives_way_to_the_code(): void
    {
        $this->seedGrants([[1, 101, '24', 'crew'], [2, 101, '03795-00024', 'crew'], [3, 101, '24', 'Store Manager']]);

        $this->migration->up();

        $this->assertDatabaseMissing('user_store_roles', ['id' => 1]);
        $this->assertDatabaseHas('user_store_roles_unmatched', ['id' => 1, 'reason' => 'duplicate']);
        $this->assertSame(24, (int) $this->storeIdOf(2));
        $this->assertSame(24, (int) $this->storeIdOf(3));   // another role: kept
    }

    public function test_no_row_is_lost_and_everything_is_in_the_backup(): void
    {
        $this->seedGrants([
            [1, 101, '03795-00001', 'crew'], [2, 102, 'all', 'crew'], [3, 103, null, 'crew'],
            [4, 104, '24', 'crew'], [5, 105, '999', 'crew'], [6, 106, '24', 'crew'], [7, 106, '03795-00024', 'crew'],
        ]);

        $this->migration->up();

        $this->assertSame(7, DB::table('user_store_roles_backup_20261222')->count());
        $this->assertSame(7, DB::table('user_store_roles')->count() + DB::table('user_store_roles_unmatched')->count());
        $this->assertSame('24', DB::table('user_store_roles_backup_20261222')->where('id', 4)->value('store_id'));
    }

    public function test_nobodys_access_widens_and_matched_grants_keep_the_same_store(): void
    {
        $this->seedGrants([
            [1, 101, '03795-00001', 'crew'], [2, 101, '03795-00002', 'shift'], [3, 102, 'all', 'crew'],
            [4, 103, '24', 'crew'], [5, 104, '999', 'crew'], [6, 105, '03795-00030', 'crew'],
        ]);

        $before = $this->accessByUser(fn ($row) => $row->store_id === null || $row->store_id === 'all'
            ? 'every'
            : DB::table('stores')->where('store_number', $row->store_id)->orWhere('id', ctype_digit((string) $row->store_id) ? (int) $row->store_id : -1)->value('store_number'));

        $this->migration->up();

        $after = $this->accessByUser(fn ($row) => $row->store_id === null ? 'every' : DB::table('stores')->where('id', $row->store_id)->value('store_number'));

        foreach ($after as $user => $stores) {
            $this->assertSame([], array_diff($stores, $before[$user] ?? []), "user {$user} gained access");
        }
        $this->assertSame(['03795-00001', '03795-00002'], $after[101]);
        $this->assertSame(['every'], $after[102]);
        $this->assertSame(['03795-00024'], $after[103]);
        $this->assertArrayNotHasKey(104, $after);   // named no store: granted nothing before either
        $this->assertSame(['03795-00030'], $after[105]);
    }

    /** @return array<int, array<int, string>> user id => sorted store codes (null codes dropped) */
    private function accessByUser(callable $storeOf): array
    {
        $map = [];
        foreach (DB::table('user_store_roles')->orderBy('id')->get() as $row) {
            $code = $storeOf($row);
            if ($code !== null) {
                $map[(int) $row->user_id][] = $code;
            }
        }

        return array_map(function ($codes) {
            $codes = array_values(array_unique($codes));
            sort($codes);

            return $codes;
        }, $map);
    }

    public function test_the_new_column_is_a_foreign_key(): void
    {
        $this->migration->up();

        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('user_store_roles')->insert(['id' => 1, 'user_id' => 101, 'store_id' => 12345, 'role_name' => 'crew', 'active' => true]);
    }

    public function test_one_user_store_role_is_still_unique(): void
    {
        $this->migration->up();

        DB::table('user_store_roles')->insert(['id' => 1, 'user_id' => 101, 'store_id' => 1, 'role_name' => 'crew', 'active' => true]);

        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('user_store_roles')->insert(['id' => 2, 'user_id' => 101, 'store_id' => 1, 'role_name' => 'crew', 'active' => true]);
    }

    public function test_numeric_enrollment_store_codes_that_are_a_store_id_get_the_code(): void
    {
        $courseId = DB::table('courses')->insertGetId(['title' => 'C', 'status' => 'published', 'created_by' => 101, 'created_at' => now(), 'updated_at' => now()]);
        $assignmentId = DB::table('course_assignments')->insertGetId(['course_id' => $courseId, 'audience' => 'people', 'assigned_by' => 101, 'due_date' => '2027-01-01', 'created_at' => now()]);
        foreach ([[1, 101, '24'], [2, 102, '03795-00001'], [3, 103, null], [4, 104, '999'], [5, 105, '99']] as [$id, $user, $code]) {
            DB::table('course_enrollments')->insert([
                'id' => $id, 'course_id' => $courseId, 'assignment_id' => $assignmentId, 'user_id' => $user, 'store_code' => $code,
                'status' => 'not_started', 'due_date' => '2027-01-01', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $this->migration->up();

        $codes = DB::table('course_enrollments')->orderBy('id')->pluck('store_code', 'id')->all();
        $this->assertSame([1 => '03795-00024', 2 => '03795-00001', 3 => null, 4 => '999', 5 => 'other'], $codes);
        $this->assertDatabaseHas('course_enrollments_store_code_backup_20261222', ['enrollment_id' => 1, 'old_store_code' => '24']);
        $this->assertSame(2, DB::table('course_enrollments_store_code_backup_20261222')->count());
    }

    public function test_down_puts_every_row_back_exactly_as_it_was(): void
    {
        $rows = [
            [1, 101, '03795-00001', 'crew'], [2, 102, 'all', 'crew'], [3, 103, null, 'crew'],
            [4, 104, '24', 'crew'], [5, 105, '999', 'crew'], [6, 106, '24', 'crew'], [7, 106, '03795-00024', 'crew'],
        ];
        $this->seedGrants($rows);

        $this->migration->up();
        $this->migration->down();

        $this->assertSame('string', $this->kind(DB::table('user_store_roles')->where('id', 1)->value('store_id')));
        foreach ($rows as [$id, , $store]) {
            $this->assertSame($store, DB::table('user_store_roles')->where('id', $id)->value('store_id'), "grant {$id}");
        }
        $this->assertFalse(Schema::hasTable('user_store_roles_unmatched'));
        $this->assertFalse(Schema::hasTable('user_store_roles_backup_20261222'));

        // Back to the migrated shape, for the rollback DatabaseMigrations runs after the test.
        $this->migration->up();
    }

    public function test_up_down_up_gives_the_same_result(): void
    {
        $this->seedGrants([[1, 101, '03795-00001', 'crew'], [2, 102, 'all', 'crew'], [4, 104, '24', 'crew'], [5, 105, '999', 'crew']]);

        $this->migration->up();
        $first = DB::table('user_store_roles')->orderBy('id')->pluck('store_id', 'id')->all();
        $this->migration->down();
        $this->migration->up();

        $this->assertEquals($first, DB::table('user_store_roles')->orderBy('id')->pluck('store_id', 'id')->all());
        $this->assertSame(1, DB::table('user_store_roles_unmatched')->count());
    }

    public function test_running_up_again_after_it_finished_changes_nothing(): void
    {
        $this->seedGrants([[1, 101, '03795-00001', 'crew'], [5, 105, '999', 'crew']]);

        $this->migration->up();
        $this->migration->up();

        $this->assertSame(1, (int) $this->storeIdOf(1));
        $this->assertSame(2, DB::table('user_store_roles_backup_20261222')->count());
        $this->assertSame(1, DB::table('user_store_roles_unmatched')->count());
    }

    private function kind(mixed $v): string
    {
        return get_debug_type($v);
    }
}
