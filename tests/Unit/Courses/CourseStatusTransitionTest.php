<?php

namespace Tests\Unit\Courses;

use App\Enums\CourseEnrollmentStatus;
use App\Enums\CourseStatus;
use PHPUnit\Framework\TestCase;

/**
 * The course and enrollment state rules - no application, no database.
 */
class CourseStatusTransitionTest extends TestCase
{
    public function test_a_draft_can_only_be_published(): void
    {
        $this->assertSame([CourseStatus::Published], CourseStatus::Draft->allowedTransitions());
        $this->assertFalse(CourseStatus::Draft->canTransitionTo(CourseStatus::Archived));
    }

    public function test_published_and_archived_move_between_each_other(): void
    {
        $this->assertTrue(CourseStatus::Published->canTransitionTo(CourseStatus::Archived));
        $this->assertTrue(CourseStatus::Archived->canTransitionTo(CourseStatus::Published));
    }

    public function test_nothing_goes_back_to_draft(): void
    {
        // Once published, people may be enrolled - a draft would hide their course.
        foreach (CourseStatus::cases() as $from) {
            $this->assertFalse($from->canTransitionTo(CourseStatus::Draft), "{$from->value} -> draft");
        }
    }

    public function test_a_no_op_move_is_refused(): void
    {
        foreach (CourseStatus::cases() as $status) {
            $this->assertFalse($status->canTransitionTo($status), "{$status->value} -> itself");
        }
    }

    public function test_only_archived_is_read_only_and_only_published_is_live(): void
    {
        $this->assertTrue(CourseStatus::Draft->isEditable());
        $this->assertTrue(CourseStatus::Published->isEditable());
        $this->assertFalse(CourseStatus::Archived->isEditable());

        $this->assertTrue(CourseStatus::Published->isLive());
        $this->assertFalse(CourseStatus::Draft->isLive());
        $this->assertFalse(CourseStatus::Archived->isLive());
    }

    public function test_enrollment_open_and_active_sets(): void
    {
        $this->assertTrue(CourseEnrollmentStatus::NotStarted->isOpen());
        $this->assertTrue(CourseEnrollmentStatus::InProgress->isOpen());
        $this->assertFalse(CourseEnrollmentStatus::Completed->isOpen());
        $this->assertFalse(CourseEnrollmentStatus::Cancelled->isOpen());

        $this->assertTrue(CourseEnrollmentStatus::Completed->isActive());
        $this->assertFalse(CourseEnrollmentStatus::Cancelled->isActive());
    }
}
