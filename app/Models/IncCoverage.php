<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * "I covered for <absent> on <date>", recorded by the coverer. Owned by this
 * service; the Data service is told about every record and delete.
 *
 * `date` is kept as a plain 'Y-m-d' string (no date cast) so it reads back the
 * same from MySQL and SQLite and compares as a string.
 */
class IncCoverage extends Model
{
    use SoftDeletes;

    protected $table = 'inc_coverages';

    protected $fillable = [
        'date', 'absent_user_id', 'covered_by_user_id', 'note',
        'deleted_reason', 'deleted_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'absent_user_id' => 'integer',
            'covered_by_user_id' => 'integer',
            'deleted_by_user_id' => 'integer',
        ];
    }

    public function absentPerson(): BelongsTo
    {
        return $this->belongsTo(IncPerson::class, 'absent_user_id', 'user_id');
    }

    public function coveredByPerson(): BelongsTo
    {
        return $this->belongsTo(IncPerson::class, 'covered_by_user_id', 'user_id');
    }

    public function deletedByPerson(): BelongsTo
    {
        return $this->belongsTo(IncPerson::class, 'deleted_by_user_id', 'user_id');
    }
}
