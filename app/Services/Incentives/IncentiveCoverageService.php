<?php

namespace App\Services\Incentives;

use App\Exceptions\IncentiveException;
use App\Models\IncCoverage;
use App\Models\IncMonth;
use App\Models\IncPerson;
use App\Models\User;
use App\Services\ToolboxEvents\ToolboxOutboxService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Records and deletes coverages. The coverer is ALWAYS the caller - never a
 * value from the request - so nobody can earn the +15% for somebody else.
 *
 * Each write and its outbox event share one transaction: Data is told about a
 * coverage exactly when it exists here.
 */
class IncentiveCoverageService
{
    public const SUBJECT_RECORDED = 'toolbox.v1.incentive.coverage.recorded';

    public const SUBJECT_DELETED = 'toolbox.v1.incentive.coverage.deleted';

    public function __construct(private readonly ToolboxOutboxService $outbox) {}

    public function record(User $caller, string $date, int $absentUserId, ?string $note): IncCoverage
    {
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $date);
        $note = $note !== null && trim($note) !== '' ? trim($note) : null;

        return DB::transaction(function () use ($caller, $day, $absentUserId, $note) {
            $coverer = IncPerson::query()->where('user_id', $caller->id)->first();
            if ($coverer === null) {
                throw IncentiveException::covererNotInPeople();
            }
            if (! $coverer->active) {
                throw IncentiveException::covererInactive();
            }

            if ($day->gt(CarbonImmutable::today())) {
                throw IncentiveException::dateInFuture();
            }

            if ($coverer->isInFirstMonthOn($day)) {
                throw IncentiveException::covererFirstMonth((string) $coverer->start_date);
            }

            if ($absentUserId === (int) $caller->id) {
                throw IncentiveException::absentIsSelf();
            }

            $absent = IncPerson::query()->where('user_id', $absentUserId)->first();
            if ($absent === null) {
                throw IncentiveException::absentNotInPeople();
            }
            if (! $absent->active) {
                throw IncentiveException::absentInactive();
            }

            $this->assertMonthOpen($day);

            // Unique among non-deleted rows only (see the migration). The lock
            // narrows the race of a double click; the check is the rule.
            $existing = IncCoverage::query()
                ->where('date', $day->format('Y-m-d'))
                ->where('absent_user_id', $absentUserId)
                ->where('covered_by_user_id', $caller->id)
                ->lockForUpdate()
                ->first();
            if ($existing !== null) {
                throw IncentiveException::duplicate((int) $existing->id);
            }

            $coverage = IncCoverage::query()->create([
                'date' => $day->format('Y-m-d'),
                'absent_user_id' => $absentUserId,
                'covered_by_user_id' => (int) $caller->id,
                'note' => $note,
            ]);

            $this->outbox->publish(self::SUBJECT_RECORDED, [
                'coverage_id' => (int) $coverage->id,
                'date' => $coverage->date,
                'absent_user_id' => (int) $coverage->absent_user_id,
                'covered_by_user_id' => (int) $coverage->covered_by_user_id,
                'note' => $coverage->note,
                'recorded_at' => $coverage->created_at->utc()->toIso8601String(),
            ]);

            if (config('toolbox.incentives.notifications.enabled', true)) {
                $this->outbox->notify([(int) $absent->user_id], [
                    'type' => 'incentive_coverage_recorded',
                    'title' => 'Coverage recorded',
                    'body' => sprintf('%s recorded that they covered for you on %s', $coverer->name, $day->format('Y-m-d')),
                    'action_url' => (string) config('toolbox.incentives.action_url'),
                ]);
            }

            return $coverage;
        });
    }

    public function delete(User $caller, int $coverageId, string $reason): IncCoverage
    {
        return DB::transaction(function () use ($caller, $coverageId, $reason) {
            $coverage = IncCoverage::withTrashed()->lockForUpdate()->findOrFail($coverageId);

            if ($coverage->trashed()) {
                throw IncentiveException::alreadyDeleted();
            }

            $this->assertMonthOpen(CarbonImmutable::createFromFormat('!Y-m-d', substr((string) $coverage->date, 0, 10)));

            $coverage->deleted_reason = trim($reason);
            $coverage->deleted_by_user_id = (int) $caller->id;
            $coverage->deleted_at = now();
            $coverage->save();

            $this->outbox->publish(self::SUBJECT_DELETED, [
                'coverage_id' => (int) $coverage->id,
                'reason' => $coverage->deleted_reason,
                'deleted_by_user_id' => (int) $coverage->deleted_by_user_id,
                'deleted_at' => $coverage->deleted_at->utc()->toIso8601String(),
            ]);

            return $coverage;
        });
    }

    private function assertMonthOpen(CarbonImmutable $day): IncMonth
    {
        $month = IncMonth::containing($day);
        if ($month === null) {
            throw IncentiveException::noMonthForDate($day->format('Y-m-d'));
        }
        if (! $month->isOpen()) {
            throw IncentiveException::monthNotOpen($month->month, $month->status->value);
        }

        return $month;
    }
}
