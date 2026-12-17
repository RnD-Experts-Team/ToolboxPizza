<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One store's published weekly scorecard - a COPY of the Data service's,
 * written by IncentiveWeekPublishedHandler. Only the latest version is kept.
 *
 * week_start is kept as a plain 'Y-m-d' string (no date cast) so it reads back
 * the same from MySQL and SQLite and compares as a string.
 */
class IncPublishedWeek extends Model
{
    public const CLOSING = 'closing';

    protected $table = 'inc_published_weeks';

    protected $fillable = ['week_start', 'store_id', 'version', 'score', 'label', 'lines', 'closing'];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'score' => 'float',
            'lines' => 'array',
            'closing' => 'array',
        ];
    }

    /** The card's line for $metric, or null. @return array<string, mixed>|null */
    public function line(string $metric): ?array
    {
        foreach ((array) $this->lines as $line) {
            if (is_array($line) && ($line['metric'] ?? null) === $metric) {
                return $line;
            }
        }

        return null;
    }

    /**
     * What a dispute item records for $metric, or null if the card has no such
     * line. Shape matches the Data service's dispute_items.snapshot.
     *
     * @return array<string, mixed>|null
     */
    public function snapshotFor(string $metric): ?array
    {
        if ($metric === self::CLOSING) {
            $c = (array) $this->closing;

            return [
                'online' => $c['online'] ?? 0,
                'store' => $c['store'] ?? 0,
                'lost' => (float) ($c['penalty'] ?? 0),
            ];
        }

        $line = $this->line($metric);
        if ($line === null) {
            return null;
        }

        return [
            'goal' => $line['goal'] ?? null,
            'actual' => $line['actual'] ?? null,
            'points' => $line['points'] ?? null,
            'max' => $line['max'] ?? null,
            'lost' => (float) ($line['lost'] ?? 0),
        ];
    }
}
