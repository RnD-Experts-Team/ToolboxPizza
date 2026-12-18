<?php

namespace App\Enums;

/**
 * What a lesson is. No PDF and no other kinds: out of scope by decision.
 */
enum CourseLessonType: string
{
    case Video = 'video';
    case Quiz = 'quiz';

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
