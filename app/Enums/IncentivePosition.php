<?php

namespace App\Enums;

/**
 * A person's position on the incentives people list. The values are the exact
 * strings the Data service (LC_PIZZA_DATA) sends.
 */
enum IncentivePosition: string
{
    case StoreManager = 'Store Manager';
    case Doubler = 'Doubler';
    case Senior = 'Senior';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $p) => $p->value, self::cases());
    }
}
