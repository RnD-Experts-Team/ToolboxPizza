<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One store-scoped role grant, replicated from pizzasys.
 *
 * `store_id` is stores.id (a foreign key), or NULL for an unscoped grant -
 * every store. It was the store CODE until 2026-12-22 (see that migration);
 * the API still speaks codes, so callers translate through stores.
 */
class UserStoreRole extends Model
{
    /**
     * Rows arrive over NATS carrying the source service's primary key, so the
     * id is supplied, never generated.
     */
    public $incrementing = false;

    protected $keyType = 'int';

    protected $fillable = [
        'id',
        'user_id',
        'store_id',
        'role_name',
        'active',
        'meta',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'store_id' => 'integer',
            'active' => 'boolean',
            'meta' => 'array',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Store, $this> */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class)->withTrashed();
    }

    /**
     * Grants that cover a given store (stores.id): the ones at that store,
     * and the unscoped ones (NULL), which cover every store.
     *
     * @param  Builder<UserStoreRole>  $query
     * @return Builder<UserStoreRole>
     */
    public function scopeCoveringStore(Builder $query, int $storeId): Builder
    {
        return $query->where(function (Builder $q) use ($storeId) {
            $q->where('store_id', $storeId)->orWhereNull('store_id');
        });
    }
}
