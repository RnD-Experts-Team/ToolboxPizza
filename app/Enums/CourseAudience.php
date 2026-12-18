<?php

namespace App\Enums;

/**
 * How an assignment picked its people.
 *
 * people:      user ids picked one by one
 * stores:      everyone holding an active grant at these store codes
 * store_roles: everyone holding one of these roles at these store codes
 *
 * Store matching is EXACT: an 'all' / NULL grant does not count, or a course
 * sent to one store would reach every HQ user too.
 */
enum CourseAudience: string
{
    case People = 'people';
    case Stores = 'stores';
    case StoreRoles = 'store_roles';

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
