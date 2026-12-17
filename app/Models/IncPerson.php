<?php

namespace App\Models;

use App\Enums\IncentivePosition;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One person on the incentives list - a COPY of the Data service's, written
 * by IncentivePersonUpsertedHandler. `user_id` is the pizzasys user id.
 *
 * start_date is kept as a plain 'Y-m-d' string (no date cast) so it reads back
 * the same from MySQL and SQLite and compares as a string.
 */
class IncPerson extends Model
{
    protected $table = 'inc_people';

    protected $fillable = ['user_id', 'name', 'position', 'shift', 'start_date', 'active'];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'position' => IncentivePosition::class,
            'shift' => 'integer',
            'active' => 'boolean',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true);
    }

    /**
     * A new hire cannot cover during their first month: true when $date falls
     * less than one month after start_date. No start_date means not new.
     */
    public function isInFirstMonthOn(CarbonImmutable $date): bool
    {
        if ($this->start_date === null || $this->start_date === '') {
            return false;
        }

        $start = CarbonImmutable::parse($this->start_date)->startOfDay();

        return $date->startOfDay()->lt($start->addMonthNoOverflow());
    }
}
