<?php

namespace App\Models;

use App\Enums\IncentiveDisputeStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * A store manager's dispute of points lost on a published week. Owned by this
 * service; the Data service decides it. Its id is the `dispute_id` both
 * services use.
 *
 * week_start is a plain 'Y-m-d' string (no date cast), as in IncCoverage.
 */
class IncDispute extends Model
{
    protected $table = 'inc_disputes';

    protected $fillable = ['store_id', 'week_start', 'explanation', 'status', 'submitted_by', 'submitted_at'];

    protected function casts(): array
    {
        return [
            'status' => IncentiveDisputeStatus::class,
            'submitted_by' => 'integer',
            'submitted_at' => 'datetime',
        ];
    }

    /** @return HasMany<IncDisputeItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(IncDisputeItem::class, 'dispute_id')->orderBy('id');
    }

    /**
     * Files. Polymorphic, so NOTHING CASCADES - disputes are never deleted
     * here, and attachments:prune tidies any orphan.
     *
     * @return MorphMany<Attachment, $this>
     */
    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable')->orderBy('id');
    }

    /** @return BelongsTo<User, $this> */
    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }
}
