<?php

namespace Tests\Concerns;

use App\Models\Store;

/**
 * Test helpers name a grant's store by CODE (as people and the API do);
 * user_store_roles.store_id holds stores.id, NULL for every store.
 */
final class GrantStore
{
    /** 'all' or null = every store; a code = that store's id (the store must exist). */
    public static function id(?string $storeCode): ?int
    {
        if ($storeCode === null || $storeCode === 'all') {
            return null;
        }

        $id = Store::withTrashed()->where('store_number', $storeCode)->value('id');
        if ($id === null) {
            throw new \LogicException("Test grant names store {$storeCode}, which the test did not create.");
        }

        return (int) $id;
    }
}
