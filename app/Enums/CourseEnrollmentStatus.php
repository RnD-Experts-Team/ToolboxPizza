<?php

namespace App\Enums;

/**
 * One person's state in one course.
 *
 * Overdue is NOT a case: it is an open enrollment past its due date, computed
 * at read time (CourseEnrollment::isOverdue / scopeOverdue).
 *
 * Completed never reverts - not when a required lesson is added later, not when
 * the course is assigned again.
 */
enum CourseEnrollmentStatus: string
{
    case NotStarted = 'not_started';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::NotStarted => 'Not started',
            self::InProgress => 'In progress',
            self::Completed => 'Completed',
            self::Cancelled => 'Cancelled',
        };
    }

    /** Still has work to do: can become overdue, gets reminders. */
    public function isOpen(): bool
    {
        return $this === self::NotStarted || $this === self::InProgress;
    }

    /** Counts in reports and "my courses". */
    public function isActive(): bool
    {
        return $this !== self::Cancelled;
    }

    /**
     * @return array<int, self>
     */
    public static function open(): array
    {
        return [self::NotStarted, self::InProgress];
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
