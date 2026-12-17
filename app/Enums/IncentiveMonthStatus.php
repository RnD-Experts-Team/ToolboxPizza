<?php

namespace App\Enums;

/**
 * Where a KPI month is, as the Data service says. Coverages can be recorded
 * and deleted only while it is open.
 *
 *   open ──▶ locked ──▶ finalized
 */
enum IncentiveMonthStatus: string
{
    case Open = 'open';
    case Locked = 'locked';
    case Finalized = 'finalized';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $s) => $s->value, self::cases());
    }
}
