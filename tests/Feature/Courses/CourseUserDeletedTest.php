<?php

namespace Tests\Feature\Courses;

use App\Enums\CourseEnrollmentStatus;
use App\Enums\CourseStatus;
use App\Services\EventConsume\Handlers\UserDeletedHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsCourseWorld;
use Tests\TestCase;

/**
 * Phase 6: someone deleted in pizzasys stops counting in course reports,
 * while their completed courses stay as history.
 */
class CourseUserDeletedTest extends TestCase
{
    use BuildsCourseWorld, RefreshDatabase;

    public function test_unfinished_courses_are_cancelled_and_finished_ones_kept(): void
    {
        $this->buildCourseWorld();
        $leaver = $this->makeUser(1, 'Leaver');
        $stayer = $this->makeUser(2, 'Stayer');

        $notStarted = $this->enroll($leaver, $this->makeCourse(CourseStatus::Published));
        $inProgress = $this->enroll($leaver, $this->makeCourse(CourseStatus::Published), CourseEnrollmentStatus::InProgress);
        $completed = $this->enroll($leaver, $this->makeCourse(CourseStatus::Published), CourseEnrollmentStatus::Completed);
        $someoneElse = $this->enroll($stayer, $this->makeCourse(CourseStatus::Published));

        app(UserDeletedHandler::class)->handle(['data' => ['user_id' => $leaver->id]]);

        $this->assertSame(CourseEnrollmentStatus::Cancelled, $notStarted->fresh()->status);
        $this->assertNotNull($notStarted->fresh()->cancelled_at);
        $this->assertSame(CourseEnrollmentStatus::Cancelled, $inProgress->fresh()->status);
        $this->assertSame(CourseEnrollmentStatus::Completed, $completed->fresh()->status, 'history stays');
        $this->assertSame(CourseEnrollmentStatus::NotStarted, $someoneElse->fresh()->status);
        $this->assertDatabaseHas('users', ['id' => $leaver->id]);

        // A redelivered event changes nothing more.
        $cancelledAt = $notStarted->fresh()->cancelled_at;
        $this->travel(5)->minutes();
        app(UserDeletedHandler::class)->handle(['data' => ['user_id' => $leaver->id]]);
        $this->assertTrue($notStarted->fresh()->cancelled_at->equalTo($cancelledAt));
    }
}
