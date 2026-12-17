<?php

namespace App\Exceptions;

/**
 * Every rule a coverage or a dispute can break. All are 422: the request was understood
 * but the coverage cannot be recorded (or deleted) as asked. `field` says
 * which input the message belongs next to, when there is one.
 *
 *     {"message": "...", "error": {"code": "COVERER_FIRST_MONTH", "field": null}}
 */
class IncentiveException extends ToolboxException
{
    private static function rule(string $message, string $code, ?string $field = null, array $context = []): self
    {
        return new self($message, $code, 422, ['field' => $field] + $context);
    }

    // ── The caller (the coverer) ───────────────────────────────────────────

    public static function covererNotInPeople(): self
    {
        return self::rule('You are not on the incentives people list, so you cannot record a coverage.', 'COVERER_NOT_IN_PEOPLE');
    }

    public static function covererInactive(): self
    {
        return self::rule('You are not active on the incentives people list, so you cannot record a coverage.', 'COVERER_INACTIVE');
    }

    public static function covererFirstMonth(string $startDate): self
    {
        return self::rule(
            'You cannot record a coverage during your first month (you started on '.$startDate.').',
            'COVERER_FIRST_MONTH',
            null,
            ['start_date' => $startDate],
        );
    }

    // ── The absent person ──────────────────────────────────────────────────

    public static function absentIsSelf(): self
    {
        return self::rule('You cannot record a coverage for yourself.', 'ABSENT_IS_SELF', 'absent_user_id');
    }

    public static function absentNotInPeople(): self
    {
        return self::rule('The absent person is not on the incentives people list.', 'ABSENT_NOT_IN_PEOPLE', 'absent_user_id');
    }

    public static function absentInactive(): self
    {
        return self::rule('The absent person is not active on the incentives people list.', 'ABSENT_INACTIVE', 'absent_user_id');
    }

    // ── The date and its month ─────────────────────────────────────────────

    public static function dateInFuture(): self
    {
        return self::rule('The date cannot be in the future.', 'DATE_IN_FUTURE', 'date');
    }

    public static function noMonthForDate(string $date): self
    {
        return self::rule("No incentives month contains {$date}.", 'MONTH_NOT_FOUND', 'date', ['date' => $date]);
    }

    public static function monthNotOpen(string $month, string $status): self
    {
        return self::rule(
            "The incentives month {$month} is {$status}; coverages can no longer be changed.",
            'MONTH_NOT_OPEN',
            'date',
            ['month' => $month, 'status' => $status],
        );
    }

    // ── The coverage itself ────────────────────────────────────────────────

    public static function duplicate(int $existingId): self
    {
        return self::rule(
            'You have already recorded covering for this person on this date.',
            'COVERAGE_DUPLICATE',
            null,
            ['coverage_id' => $existingId],
        );
    }

    public static function alreadyDeleted(): self
    {
        return self::rule('This coverage has already been deleted.', 'COVERAGE_ALREADY_DELETED');
    }

    // ── Disputes ───────────────────────────────────────────────────────────

    public static function weekNotPublished(string $storeId, string $weekStart): self
    {
        return self::rule(
            "The week of {$weekStart} has not been published for store {$storeId}.",
            'WEEK_NOT_PUBLISHED',
            'week_start',
            ['store_id' => $storeId, 'week_start' => $weekStart],
        );
    }

    public static function monthLocked(string $month, string $status): self
    {
        return self::rule(
            "The incentives month {$month} is {$status}; disputes for its weeks can no longer be submitted or changed.",
            'MONTH_LOCKED',
            'week_start',
            ['month' => $month, 'status' => $status],
        );
    }

    public static function noMetrics(): self
    {
        return self::rule('Pick at least one line to dispute.', 'NO_METRICS', 'metrics');
    }

    public static function unknownMetric(string $metric): self
    {
        return self::rule(
            "The scorecard has no {$metric} line.",
            'UNKNOWN_METRIC',
            'metrics',
            ['metric' => $metric],
        );
    }

    public static function metricNotLost(string $metric): self
    {
        return self::rule(
            "No points were lost on {$metric} that week, so there is nothing to dispute.",
            'METRIC_NOT_LOST',
            'metrics',
            ['metric' => $metric],
        );
    }

    public static function metricAlreadyDisputed(string $metric, int $disputeId): self
    {
        return self::rule(
            "{$metric} has already been disputed for this week.",
            'METRIC_ALREADY_DISPUTED',
            'metrics',
            ['metric' => $metric, 'dispute_id' => $disputeId],
        );
    }

    /** Also for a dispute of ANOTHER store: a 404 does not confirm the id exists. */
    public static function disputeNotFound(int $disputeId): self
    {
        return new self('Dispute not found.', 'DISPUTE_NOT_FOUND', 404, ['dispute_id' => $disputeId]);
    }
}
