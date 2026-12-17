<?php

namespace App\Services\Incentives;

use App\Models\IncCoverage;
use App\Models\IncMonth;
use App\Models\IncPerson;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The reads: the "who was absent" list, the caller's own coverages and the
 * specialist's month view.
 *
 * A month is its weeks (Tuesday..Monday) when Data has sent it, so the lists
 * match what the KPI counts; before that, the plain calendar month.
 */
class IncentiveQueryService
{
    /** @return array<int, array<string, mixed>> */
    public function people(int $callerId): array
    {
        return IncPerson::query()->active()
            ->where('user_id', '!=', $callerId)
            ->orderBy('name')
            ->get()
            ->map(fn (IncPerson $p) => [
                'user_id' => (int) $p->user_id,
                'name' => $p->name,
                'position' => $p->position->value,
                'shift' => $p->shift,
            ])
            ->all();
    }

    /** @return array<string, mixed> */
    public function mine(int $callerId, string $month): array
    {
        [$from, $to, $status] = $this->range($month);

        $rows = $this->base($from, $to)
            ->where(fn (Builder $q) => $q->where('covered_by_user_id', $callerId)->orWhere('absent_user_id', $callerId))
            ->get();

        $data = $rows->map(fn (IncCoverage $c) => [
            'role' => (int) $c->covered_by_user_id === $callerId ? 'covered' : 'was_covered',
        ] + $this->present($c))->all();

        return [
            'month' => $month,
            'month_status' => $status,
            'from' => $from,
            'to' => $to,
            'summary' => [
                'covered' => count(array_filter($data, fn ($r) => $r['role'] === 'covered')),
                'was_covered' => count(array_filter($data, fn ($r) => $r['role'] === 'was_covered')),
            ],
            'data' => $data,
        ];
    }

    /** @return array<string, mixed> */
    public function month(string $month): array
    {
        [$from, $to, $status] = $this->range($month);

        $data = $this->base($from, $to)->withTrashed()->get()
            ->map(fn (IncCoverage $c) => $this->present($c))->all();

        return [
            'month' => $month,
            'month_status' => $status,
            'from' => $from,
            'to' => $to,
            'data' => $data,
        ];
    }

    /** @return array<string, mixed> */
    public function present(IncCoverage $c): array
    {
        $c->loadMissing(['absentPerson', 'coveredByPerson', 'deletedByPerson']);

        return [
            'id' => (int) $c->id,
            'date' => substr((string) $c->date, 0, 10),
            'absent_user_id' => (int) $c->absent_user_id,
            'absent_name' => $c->absentPerson?->name,
            'covered_by_user_id' => (int) $c->covered_by_user_id,
            'covered_by_name' => $c->coveredByPerson?->name,
            'note' => $c->note,
            'recorded_at' => $c->created_at?->utc()->toIso8601String(),
            'deleted' => $c->deleted_at !== null,
            'deleted_at' => $c->deleted_at?->utc()->toIso8601String(),
            'deleted_reason' => $c->deleted_reason,
            'deleted_by_user_id' => $c->deleted_by_user_id !== null ? (int) $c->deleted_by_user_id : null,
            'deleted_by_name' => $c->deletedByPerson?->name,
        ];
    }

    private function base(string $from, string $to): Builder
    {
        return IncCoverage::query()
            ->with(['absentPerson', 'coveredByPerson', 'deletedByPerson'])
            ->whereBetween('date', [$from, $to])
            ->orderBy('date')
            ->orderBy('id');
    }

    /** @return array{0: string, 1: string, 2: string|null} */
    private function range(string $month): array
    {
        $row = IncMonth::query()->where('month', $month)->first();
        if ($row !== null && ($range = $row->dateRange()) !== null) {
            return [$range[0], $range[1], $row->status->value];
        }

        $first = CarbonImmutable::createFromFormat('!Y-m', $month);

        return [$first->format('Y-m-d'), $first->endOfMonth()->format('Y-m-d'), $row?->status->value];
    }
}
