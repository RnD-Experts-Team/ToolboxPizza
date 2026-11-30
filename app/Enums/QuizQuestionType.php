<?php

namespace App\Enums;

/**
 * single:   exactly one correct option, all-or-nothing points.
 * multiple: one or more correct options, partial credit
 *           points × max(0, (good − bad) / correct).
 */
enum QuizQuestionType: string
{
    case Single = 'single';
    case Multiple = 'multiple';

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
