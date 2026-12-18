<?php

namespace App\Enums;

/**
 * Where a course is in its life. Courses are never deleted, only archived.
 *
 *   draft ──publish──▶ published ──archive──▶ archived
 *                          ▲                      │
 *                          └──────restore─────────┘
 *
 * There is no way back to draft: once published, people may be enrolled.
 */
enum CourseStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Archived = 'archived';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Published => 'Published',
            self::Archived => 'Archived',
        };
    }

    /**
     * @return array<int, self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Draft => [self::Published],
            self::Published => [self::Archived],
            self::Archived => [self::Published],
        };
    }

    public function canTransitionTo(self $to): bool
    {
        return in_array($to, $this->allowedTransitions(), true);
    }

    /** Archived courses are read-only: COURSE_ARCHIVED on any edit. */
    public function isEditable(): bool
    {
        return $this !== self::Archived;
    }

    /** Only a published course can be assigned or learned. */
    public function isLive(): bool
    {
        return $this === self::Published;
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
