<?php

namespace App\Models;

use App\Enums\IncentiveMonthStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * One KPI month - a COPY of the Data service's, written by
 * IncentiveMonthUpdatedHandler. `weeks` holds the week-start dates ('Y-m-d',
 * Tuesdays); each week is Tuesday..Monday, so a month's dates need not match
 * its calendar month.
 */
class IncMonth extends Model
{
    protected $table = 'inc_months';

    protected $fillable = ['month', 'status', 'weeks'];

    protected function casts(): array
    {
        return [
            'status' => IncentiveMonthStatus::class,
            'weeks' => 'array',
        ];
    }

    public function isOpen(): bool
    {
        return $this->status === IncentiveMonthStatus::Open;
    }

    public function covers(CarbonImmutable $date): bool
    {
        $day = $date->format('Y-m-d');

        foreach ((array) $this->weeks as $start) {
            $from = CarbonImmutable::parse($start);
            if ($day >= $from->format('Y-m-d') && $day <= $from->addDays(6)->format('Y-m-d')) {
                return true;
            }
        }

        return false;
    }

    /**
     * First and last day of the month's weeks, or null if it has none.
     *
     * @return array{0: string, 1: string}|null
     */
    public function dateRange(): ?array
    {
        $weeks = array_values(array_filter((array) $this->weeks, 'is_string'));
        if ($weeks === []) {
            return null;
        }
        sort($weeks);

        return [$weeks[0], CarbonImmutable::parse(end($weeks))->addDays(6)->format('Y-m-d')];
    }

    /**
     * The month whose weeks contain $date. Only the neighbouring months can,
     * so only those are loaded.
     */
    public static function containing(CarbonImmutable $date): ?self
    {
        $candidates = [
            $date->subMonthNoOverflow()->format('Y-m'),
            $date->format('Y-m'),
            $date->addMonthNoOverflow()->format('Y-m'),
        ];

        return self::query()->whereIn('month', $candidates)->get()
            ->first(fn (self $m) => $m->covers($date));
    }

    /**
     * The Tuesdays that start the weeks of 'Y-m' by the majority rule: a week
     * belongs to the month holding at least 4 of its 7 days, i.e. its Friday.
     * Data owns the real list; this is for the demo seeder and tests.
     *
     * @return array<int, string>
     */
    public static function majorityWeeksFor(string $month): array
    {
        $first = CarbonImmutable::createFromFormat('!Y-m', $month);
        // The Tuesday on or before the 1st, then every Tuesday after it.
        $tuesday = $first->subDays(($first->dayOfWeekIso - 2 + 7) % 7);

        $weeks = [];
        for ($t = $tuesday; $t->lte($first->endOfMonth()); $t = $t->addWeek()) {
            if ($t->addDays(3)->format('Y-m') === $month) {
                $weeks[] = $t->format('Y-m-d');
            }
        }

        return $weeks;
    }
}
