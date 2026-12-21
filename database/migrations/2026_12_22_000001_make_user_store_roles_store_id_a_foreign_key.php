<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * user_store_roles.store_id: from the store CODE ("03795-00001", 'all' or
 * NULL) to stores.id with a foreign key. NULL now means "every store" (a
 * foreign key cannot hold 'all').
 *
 * Built so that running `php artisan migrate` on live data loses nothing and
 * widens nobody's access:
 *
 *  - Every row is first copied, untouched, to user_store_roles_backup_20261222.
 *  - The type is never changed in place (MySQL would turn "03795-00001" into
 *    3795): a new column is filled and swapped in.
 *  - A code becomes its store's id. A number that is a store's id (old rows
 *    that saved pizzasys' store pk, e.g. "24") keeps it. 'all' and NULL
 *    become NULL.
 *  - A row that names no store is NEVER turned into NULL (that would be every
 *    store). It is copied to user_store_roles_unmatched with the reason, then
 *    taken out. Such a row grants nothing today: it matches no store.
 *  - Two rows that become the same (user, store, role) keep the one saved by
 *    code; the other goes to user_store_roles_unmatched as a duplicate.
 *  - Before the old column is dropped, the counts must add up, or this throws
 *    and the old column stays.
 *  - course_enrollments.store_code keeps holding codes (it is what the course
 *    reports show). Its numeric values that are a store's id become that
 *    store's code; the old values go to course_enrollments_store_code_backup_20261222.
 *
 * Safe to run again after a failure: each step checks what is already done.
 * down() puts every row back as it was. The backup tables are kept; a later
 * migration drops them once the change has proven itself.
 */
return new class extends Migration
{
    public const BACKUP = 'user_store_roles_backup_20261222';

    public const UNMATCHED = 'user_store_roles_unmatched';

    public const ENROLLMENT_BACKUP = 'course_enrollments_store_code_backup_20261222';

    public function up(): void
    {
        $this->backUp();
        $this->createUnmatchedTable();

        if (! Schema::hasColumn('user_store_roles', 'store_ref')
            && $this->columnType('user_store_roles', 'store_id') !== 'int') {
            Schema::table('user_store_roles', function (Blueprint $table) {
                $table->unsignedBigInteger('store_ref')->nullable();
            });
        }

        if (Schema::hasColumn('user_store_roles', 'store_ref')) {
            $this->fillStoreRef();
            $this->assertNothingLost();
            $this->swapColumns();
        }

        $this->fixEnrollmentStoreCodes();
    }

    public function down(): void
    {
        // Safe to run twice: the column part only runs while store_id is
        // still the integer foreign key; the rest is guarded by hasTable().
        if ($this->columnType('user_store_roles', 'store_id') === 'int') {
            $this->restoreCodeColumn();
        }

        // The rows taken out come back as they were.
        if (Schema::hasTable(self::UNMATCHED)) {
            DB::table(self::UNMATCHED)->orderBy('id')->each(function ($row) {
                DB::table('user_store_roles')->insertOrIgnore($this->rowValues($row));
            });
            Schema::drop(self::UNMATCHED);
        }

        if (Schema::hasTable(self::ENROLLMENT_BACKUP)) {
            DB::table(self::ENROLLMENT_BACKUP)->orderBy('enrollment_id')->each(function ($row) {
                DB::table('course_enrollments')->where('id', $row->enrollment_id)->update(['store_code' => $row->old_store_code]);
            });
            Schema::drop(self::ENROLLMENT_BACKUP);
        }

        Schema::dropIfExists(self::BACKUP);
    }

    /** down(): store_id back to the string column holding codes / 'all'. */
    private function restoreCodeColumn(): void
    {
        Schema::table('user_store_roles', function (Blueprint $table) {
            $table->dropForeign(['store_id']);
            $table->dropUnique('usr_store_role_unique');
            $table->dropIndex('user_store_roles_user_id_store_id_index');
            $table->dropIndex('user_store_roles_store_id_active_index');
        });

        Schema::table('user_store_roles', function (Blueprint $table) {
            $table->string('store_code')->nullable();
        });

        // Rows that were there before: their exact old value. Rows added since:
        // the store's code, or 'all' (what the old handler wrote) for NULL.
        $codes = DB::table('stores')->pluck('store_number', 'id');
        $old = Schema::hasTable(self::BACKUP) ? DB::table(self::BACKUP)->pluck('store_id', 'id') : collect();

        DB::table('user_store_roles')->orderBy('id')->each(function ($row) use ($codes, $old) {
            $value = $old->has($row->id)
                ? $old[$row->id]
                : ($row->store_id === null ? 'all' : ($codes[$row->store_id] ?? (string) $row->store_id));

            DB::table('user_store_roles')->where('id', $row->id)->update(['store_code' => $value]);
        });

        Schema::table('user_store_roles', function (Blueprint $table) {
            $table->dropColumn('store_id');
        });
        Schema::table('user_store_roles', function (Blueprint $table) {
            $table->renameColumn('store_code', 'store_id');
        });
        Schema::table('user_store_roles', function (Blueprint $table) {
            $table->index(['user_id', 'store_id']);
            $table->index(['store_id', 'active']);
            $table->unique(['user_id', 'store_id', 'role_name'], 'usr_store_role_unique');
        });
    }

    // ── up() steps ─────────────────────────────────────────────────────────

    /** An untouched copy of every row, made once (a re-run keeps the first copy). */
    private function backUp(): void
    {
        if (Schema::hasTable(self::BACKUP)) {
            return;
        }

        Schema::create(self::BACKUP, function (Blueprint $table) {
            $this->rowColumns($table);
        });

        DB::table('user_store_roles')->orderBy('id')->chunk(500, function ($rows) {
            DB::table(self::BACKUP)->insert($rows->map(fn ($row) => $this->rowValues($row))->all());
        });
    }

    private function createUnmatchedTable(): void
    {
        if (Schema::hasTable(self::UNMATCHED)) {
            return;
        }

        Schema::create(self::UNMATCHED, function (Blueprint $table) {
            $this->rowColumns($table);
            // no_store: names no store. duplicate: another row already grants the same.
            $table->string('reason', 20);
            $table->timestamp('moved_at')->nullable();
        });
    }

    /** Works out each row's store id, and takes out the rows that have none. */
    private function fillStoreRef(): void
    {
        $byCode = DB::table('stores')->pluck('id', 'store_number')->mapWithKeys(fn ($id, $code) => [(string) $code => (int) $id]);
        $ids = DB::table('stores')->pluck('id')->map(fn ($id) => (int) $id)->flip();

        $taken = [];      // "user|store|role" => true, for rows kept
        $byNumber = [];   // rows matched by a stores.id value, checked for duplicates last
        $out = [];        // id => reason

        foreach (DB::table('user_store_roles')->orderBy('id')->get() as $row) {
            $value = $row->store_id === null ? null : (string) $row->store_id;

            if ($value === null || $value === 'all') {
                $this->setRef($row->id, null);

                continue;
            }

            if (isset($byCode[$value])) {
                $this->setRef($row->id, $byCode[$value]);
                $taken["{$row->user_id}|{$byCode[$value]}|{$row->role_name}"] = true;

                continue;
            }

            if (ctype_digit($value) && $ids->has((int) $value)) {
                $byNumber[] = [$row, (int) $value];

                continue;
            }

            $out[$row->id] = 'no_store';
        }

        // A row saved by number that duplicates one saved by code gives way.
        foreach ($byNumber as [$row, $storeId]) {
            $key = "{$row->user_id}|{$storeId}|{$row->role_name}";
            if (isset($taken[$key])) {
                $out[$row->id] = 'duplicate';

                continue;
            }
            $taken[$key] = true;
            $this->setRef($row->id, $storeId);
        }

        foreach ($out as $id => $reason) {
            $row = DB::table('user_store_roles')->where('id', $id)->first();
            if ($row === null) {
                continue;
            }

            DB::transaction(function () use ($row, $reason) {
                DB::table(self::UNMATCHED)->insertOrIgnore($this->rowValues($row) + ['reason' => $reason, 'moved_at' => now()]);
                DB::table('user_store_roles')->where('id', $row->id)->delete();
            });
        }

        if ($out !== []) {
            Log::warning('[migration] user_store_roles rows that name no store were moved to '.self::UNMATCHED, [
                'no_store' => count(array_filter($out, fn ($r) => $r === 'no_store')),
                'duplicate' => count(array_filter($out, fn ($r) => $r === 'duplicate')),
            ]);
        }
    }

    /** Stops before the old column is dropped unless every row is accounted for. */
    private function assertNothingLost(): void
    {
        $before = DB::table(self::BACKUP)->count();
        $after = DB::table('user_store_roles')->count() + DB::table(self::UNMATCHED)->count();

        // Rows added by the consumer between the backup and now are in neither
        // side of the backup, so "after" may only be larger, never smaller.
        $missing = DB::table(self::BACKUP)
            ->whereNotIn('id', DB::table('user_store_roles')->select('id'))
            ->whereNotIn('id', DB::table(self::UNMATCHED)->select('id'))
            ->count();

        if ($missing > 0 || $after < $before) {
            throw new RuntimeException("user_store_roles: {$missing} row(s) would be lost ({$before} before, {$after} after). Nothing was dropped.");
        }

        // A row naming one store must never become "every store".
        $widened = DB::table('user_store_roles')
            ->whereNull('store_ref')
            ->whereNotNull('store_id')
            ->where('store_id', '!=', 'all')
            ->count();

        if ($widened > 0) {
            throw new RuntimeException("user_store_roles: {$widened} row(s) naming one store would become every store. Nothing was dropped.");
        }
    }

    private function swapColumns(): void
    {
        Schema::table('user_store_roles', function (Blueprint $table) {
            $table->dropUnique('usr_store_role_unique');
            $table->dropIndex('user_store_roles_user_id_store_id_index');
            $table->dropIndex('user_store_roles_store_id_active_index');
        });
        Schema::table('user_store_roles', function (Blueprint $table) {
            $table->dropColumn('store_id');
        });
        Schema::table('user_store_roles', function (Blueprint $table) {
            $table->renameColumn('store_ref', 'store_id');
        });
        Schema::table('user_store_roles', function (Blueprint $table) {
            $table->index(['user_id', 'store_id']);
            $table->index(['store_id', 'active']);
            $table->unique(['user_id', 'store_id', 'role_name'], 'usr_store_role_unique');
            // Not nullOnDelete: NULL is every store.
            $table->foreign('store_id')->references('id')->on('stores')->cascadeOnDelete();
        });
    }

    /** course_enrollments.store_code stays a code; numbers that are a store's id get its code. */
    private function fixEnrollmentStoreCodes(): void
    {
        if (! Schema::hasTable(self::ENROLLMENT_BACKUP)) {
            Schema::create(self::ENROLLMENT_BACKUP, function (Blueprint $table) {
                $table->unsignedBigInteger('enrollment_id')->primary();
                $table->string('old_store_code', 20)->nullable();
                $table->string('new_store_code', 20)->nullable();
            });
        }

        $codes = DB::table('stores')->pluck('store_number', 'id');
        $known = $codes->flip();

        DB::table('course_enrollments')->whereNotNull('store_code')->orderBy('id')->select(['id', 'store_code'])
            ->each(function ($e) use ($codes, $known) {
                $value = (string) $e->store_code;

                if ($known->has($value) || ! ctype_digit($value) || ! $codes->has((int) $value)) {
                    return;
                }

                DB::transaction(function () use ($e, $value, $codes) {
                    DB::table(self::ENROLLMENT_BACKUP)->insertOrIgnore([
                        'enrollment_id' => $e->id,
                        'old_store_code' => $value,
                        'new_store_code' => $codes[(int) $value],
                    ]);
                    DB::table('course_enrollments')->where('id', $e->id)->update(['store_code' => $codes[(int) $value]]);
                });
            });
    }

    // ── helpers ────────────────────────────────────────────────────────────

    private function setRef(int $id, ?int $storeId): void
    {
        DB::table('user_store_roles')->where('id', $id)->update(['store_ref' => $storeId]);
    }

    /** The columns of a user_store_roles row, with store_id as the original text. */
    private function rowColumns(Blueprint $table): void
    {
        $table->unsignedBigInteger('id')->primary();
        $table->unsignedBigInteger('user_id');
        $table->string('store_id')->nullable();
        $table->string('role_name');
        $table->boolean('active')->default(true);
        $table->json('meta')->nullable();
        $table->timestamps();
    }

    /** @return array<string, mixed> */
    private function rowValues(object $row): array
    {
        return [
            'id' => $row->id,
            'user_id' => $row->user_id,
            'store_id' => $row->store_id === null ? null : (string) $row->store_id,
            'role_name' => $row->role_name,
            'active' => $row->active,
            'meta' => $row->meta,
            'created_at' => $row->created_at,
            'updated_at' => $row->updated_at,
        ];
    }

    /** 'int' when the column is already an integer (the swap is done), else 'other'. */
    private function columnType(string $table, string $column): string
    {
        $type = strtolower((string) Schema::getColumnType($table, $column));

        return str_contains($type, 'int') ? 'int' : 'other';
    }
};
