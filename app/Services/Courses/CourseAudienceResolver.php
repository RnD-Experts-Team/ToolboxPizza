<?php

namespace App\Services\Courses;

use App\Enums\CourseAudience;
use App\Models\Store;
use App\Models\User;
use App\Models\UserStoreRole;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Turns an assignment choice into people, and answers the pickers that make
 * the choice (GET course-audience).
 *
 * STORE MATCHING IS EXACT. An unscoped grant (store_id NULL) means "this role
 * everywhere" for permissions, but for training it would mean a course sent to
 * ONE store reaches every HQ person too. So only rows naming a real store
 * count - the opposite of UserStoreRole::scopeCoveringStore().
 *
 * user_store_roles.store_id is stores.id; everything this class answers or
 * takes speaks store CODES (store_number), as the API always has.
 *
 * Roles match by name, as replicated; the pizzasys role hierarchy is not here
 * (same as workbooks): a general manager matches `crew` only if they hold it.
 */
class CourseAudienceResolver
{
    /** People shown per audience search. */
    public const SEARCH_LIMIT = 50;

    /**
     * user id => the store code they were reached through (null when picked
     * by name and they hold no single store).
     *
     * @param  array<int, int>  $userIds
     * @param  array<int, string>  $stores
     * @param  array<int, string>  $roles
     * @return array<int, ?string>
     */
    public function resolve(CourseAudience $audience, array $userIds = [], array $stores = [], array $roles = []): array
    {
        return match ($audience) {
            CourseAudience::People => $this->people($userIds),
            CourseAudience::Stores => $this->byGrant($stores, []),
            CourseAudience::StoreRoles => $this->byGrant($stores, $roles),
        };
    }

    /**
     * Picked one by one. Ids with no local user (not replicated yet) are
     * dropped. Each person's store is theirs if they hold exactly one.
     *
     * @param  array<int, int>  $userIds
     * @return array<int, ?string>
     */
    private function people(array $userIds): array
    {
        $ids = User::query()->whereIn('id', array_unique($userIds))->pluck('id')->all();
        $storesOf = $this->storeCodesOf($ids);

        $result = [];
        foreach ($ids as $id) {
            $codes = $storesOf[$id] ?? [];
            $result[(int) $id] = count($codes) === 1 ? $codes[0] : null;
        }

        return $result;
    }

    /**
     * Everyone holding an active grant at one of these stores (and, when
     * given, with one of these roles). No stores = every real store, which is
     * how "every shift manager everywhere" is expressed. Someone reached
     * through several of the chosen stores is counted under the first code.
     *
     * @param  array<int, string>  $stores
     * @param  array<int, string>  $roles
     * @return array<int, ?string>
     */
    private function byGrant(array $stores, array $roles): array
    {
        $rows = $this->realGrants()
            ->when($stores !== [], fn (Builder $q) => $q->whereIn('stores.store_number', $stores))
            ->when($roles !== [], fn (Builder $q) => $q->whereIn('user_store_roles.role_name', $roles))
            ->orderBy('user_store_roles.user_id')
            ->orderBy('stores.store_number')
            ->get(['user_store_roles.user_id', 'stores.store_number']);

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row->user_id] ??= (string) $row->store_number;
        }

        return $result;
    }

    // ── Pickers ────────────────────────────────────────────────────────────

    /**
     * Every store, with how many people a "stores" assignment there would reach.
     *
     * @return array<int, array{store_number: string, name: string, people: int}>
     */
    public function stores(): array
    {
        $counts = $this->realGrants()
            ->select('stores.store_number', DB::raw('COUNT(DISTINCT user_store_roles.user_id) as people'))
            ->groupBy('stores.store_number')
            ->pluck('people', 'store_number');

        return Store::query()->orderBy('store_number')->get(['store_number', 'name'])
            ->map(fn (Store $s) => [
                'store_number' => $s->store_number,
                'name' => $s->name,
                'people' => (int) ($counts[$s->store_number] ?? 0),
            ])->all();
    }

    /**
     * The roles that actually exist at real stores, with how many people hold each.
     *
     * @return array<int, array{name: string, people: int}>
     */
    public function roles(): array
    {
        return $this->realGrants()
            ->select('user_store_roles.role_name', DB::raw('COUNT(DISTINCT user_store_roles.user_id) as people'))
            ->groupBy('user_store_roles.role_name')
            ->orderBy('user_store_roles.role_name')
            ->get()
            ->map(fn ($r) => ['name' => (string) $r->role_name, 'people' => (int) $r->people])
            ->all();
    }

    /**
     * People whose name or email matches, with the stores they hold - for the
     * "people" picker and for finding someone in the reports.
     *
     * @return array<int, array{id: int, name: string, email: string, stores: array<int, string>}>
     */
    public function searchPeople(string $search): array
    {
        $like = '%'.addcslashes($search, '%_\\').'%';

        $users = User::query()
            ->where(fn (Builder $q) => $q->where('name', 'like', $like)->orWhere('email', 'like', $like))
            ->orderBy('name')
            ->orderBy('id')
            ->limit(self::SEARCH_LIMIT)
            ->get(['id', 'name', 'email']);

        $storesOf = $this->storeCodesOf($users->pluck('id')->all());

        return $users->map(fn (User $u) => [
            'id' => $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'stores' => $storesOf[$u->id] ?? [],
        ])->all();
    }

    // ── Internals ──────────────────────────────────────────────────────────

    /**
     * Active grants at a real store (joined, so stores.store_number is the
     * code), held by a user who exists here. The inner join drops unscoped
     * grants (store_id NULL).
     *
     * @return Builder<UserStoreRole>
     */
    private function realGrants(): Builder
    {
        return UserStoreRole::query()
            ->join('users', 'users.id', '=', 'user_store_roles.user_id')
            ->join('stores', 'stores.id', '=', 'user_store_roles.store_id')
            ->where('user_store_roles.active', true);
    }

    /**
     * The person's store code when they hold a real store grant at exactly
     * one store, else null - the same rule as people().
     */
    public function storeOf(int $userId): ?string
    {
        $codes = $this->storeCodesOf([$userId])[$userId] ?? [];

        return count($codes) === 1 ? $codes[0] : null;
    }

    /**
     * @param  array<int, int>  $userIds
     * @return array<int, array<int, string>> user id => sorted distinct store codes
     */
    private function storeCodesOf(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        return $this->realGrants()
            ->whereIn('user_store_roles.user_id', $userIds)
            ->distinct()
            ->orderBy('stores.store_number')
            ->get(['user_store_roles.user_id', 'stores.store_number'])
            ->groupBy('user_id')
            ->map(fn (Collection $rows) => $rows->pluck('store_number')->map(fn ($c) => (string) $c)->unique()->values()->all())
            ->all();
    }
}
