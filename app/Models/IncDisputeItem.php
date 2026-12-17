<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One disputed line. `snapshot` is copied from the published card on the
 * server; the decision columns hold the Data service's latest decision.
 */
class IncDisputeItem extends Model
{
    protected $table = 'inc_dispute_items';

    protected $fillable = ['dispute_id', 'metric', 'snapshot', 'category', 'percent', 'points_returned', 'decided_at'];

    protected function casts(): array
    {
        return [
            'dispute_id' => 'integer',
            'snapshot' => 'array',
            'percent' => 'float',
            'points_returned' => 'float',
            'decided_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<IncDispute, $this> */
    public function dispute(): BelongsTo
    {
        return $this->belongsTo(IncDispute::class, 'dispute_id');
    }
}
