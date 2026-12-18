<?php

namespace Tests\Feature\Courses;

use App\Enums\CourseEnrollmentStatus;
use App\Enums\CourseStatus;
use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\ToolboxOutboxEvent;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsCourseWorld;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * courses:send-reminders: "due soon" and "overdue", to the learner, each ONCE
 * per enrollment - until the due date moves.
 */
class CourseReminderTest extends TestCase
{
    use BuildsCourseWorld, FakesAuthServer, RefreshDatabase;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildCourseWorld();
        config(['toolbox.courses.notifications.enabled' => true, 'toolbox.courses.reminder_days_before' => 2]);
        $this->course = $this->makeCourse(CourseStatus::Published, ['title' => 'Food safety']);
    }

    private function due(int $days): string
    {
        return now('UTC')->addDays($days)->toDateString();
    }

    /**
     * @return array<int, array{type: string, users: array<int, int>, title: string, body: string}>
     */
    private function sent(): array
    {
        return ToolboxOutboxEvent::query()->orderBy('id')->get()->map(function ($e) {
            $users = $e->payload['data']['users'];

            return [
                'type' => $users[0]['data']['type'],
                'users' => array_column($users, 'id'),
                'title' => $users[0]['data']['title'],
                'body' => $users[0]['data']['body'],
            ];
        })->all();
    }

    public function test_due_soon_covers_today_up_to_the_window_and_goes_once(): void
    {
        $today = $this->enroll($this->makeUser(1), $this->course, dueDate: $this->due(0));
        $tomorrow = $this->enroll($this->makeUser(2), $this->course, CourseEnrollmentStatus::InProgress, $this->due(1));
        $inTwo = $this->enroll($this->makeUser(3), $this->course, dueDate: $this->due(2));
        $this->enroll($this->makeUser(4), $this->course, dueDate: $this->due(3));   // outside the window

        $this->artisan('courses:send-reminders')->expectsOutputToContain('due soon: 3')->assertSuccessful();

        $sent = $this->sent();
        $this->assertSame(['course_due_soon', 'course_due_soon', 'course_due_soon'], array_column($sent, 'type'));
        $this->assertEqualsCanonicalizing([1, 2, 3], array_merge(...array_column($sent, 'users')));
        $this->assertSame('Due soon: Food safety', $sent[0]['title']);
        $this->assertEqualsCanonicalizing(['It is due today.', 'It is due tomorrow.', 'It is due '.now('UTC')->addDays(2)->format('M j, Y').'.'], array_column($sent, 'body'));
        foreach ([$today, $tomorrow, $inTwo] as $e) {
            $this->assertNotNull($e->fresh()->reminded_soon_at);
        }

        // A second run (or tomorrow's) sends nothing again.
        $this->artisan('courses:send-reminders')->expectsOutputToContain('due soon: 0')->assertSuccessful();
        $this->assertCount(3, ToolboxOutboxEvent::all());
    }

    public function test_overdue_goes_once_to_the_learner_and_never_also_as_due_soon(): void
    {
        $late = $this->enroll($this->makeUser(1), $this->course, CourseEnrollmentStatus::InProgress, $this->due(-1));

        $this->artisan('courses:send-reminders')
            ->expectsOutputToContain('due soon: 0')
            ->expectsOutputToContain('overdue:  1')
            ->assertSuccessful();

        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $this->assertSame('course_overdue', $sent[0]['type']);
        $this->assertSame([1], $sent[0]['users'], 'the learner only - no manager');
        $this->assertSame('Overdue: Food safety', $sent[0]['title']);
        $this->assertNotNull($late->fresh()->reminded_overdue_at);
        $this->assertNull($late->fresh()->reminded_soon_at);

        $this->travel(1)->days();
        $this->artisan('courses:send-reminders')->expectsOutputToContain('overdue:  0');
    }

    public function test_someone_reminded_as_due_soon_still_gets_overdue_later(): void
    {
        $e = $this->enroll($this->makeUser(1), $this->course, dueDate: $this->due(1));

        $this->artisan('courses:send-reminders');
        $this->travel(2)->days();
        $this->artisan('courses:send-reminders');

        $this->assertSame(['course_due_soon', 'course_overdue'], array_column($this->sent(), 'type'));
        $this->assertNotNull($e->fresh()->reminded_overdue_at);
    }

    public function test_completed_cancelled_and_unpublished_courses_get_nothing(): void
    {
        $this->enroll($this->makeUser(1), $this->course, CourseEnrollmentStatus::Completed, $this->due(-3));
        $this->enroll($this->makeUser(2), $this->course, CourseEnrollmentStatus::Cancelled, $this->due(1));
        $this->enroll($this->makeUser(3), $this->makeCourse(CourseStatus::Archived), dueDate: $this->due(-1));
        $this->enroll($this->makeUser(4), $this->makeCourse(CourseStatus::Draft), dueDate: $this->due(1));

        $this->artisan('courses:send-reminders')->assertSuccessful();

        $this->assertSame(0, ToolboxOutboxEvent::query()->count());
    }

    public function test_moving_the_due_date_re_arms_the_reminders(): void
    {
        $this->fakeAuthServer($this->trainer);
        $e = $this->enroll($this->makeUser(1), $this->course, dueDate: $this->due(1));
        $this->artisan('courses:send-reminders');

        $this->postJson("/api/v1/course-enrollments/{$e->id}", ['due_date' => $this->due(2)], $this->headers())->assertOk();
        $this->artisan('courses:send-reminders')->expectsOutputToContain('due soon: 1');

        $this->assertCount(2, $this->sent());
    }

    public function test_people_of_one_course_and_date_share_envelopes_of_at_most_500(): void
    {
        $now = now();
        User::query()->insert(array_map(fn (int $id) => [
            'id' => $id, 'name' => "U{$id}", 'email' => "r{$id}@example.com", 'created_at' => $now, 'updated_at' => $now,
        ], range(20_001, 20_501)));
        $assignment = $this->makeAssignment($this->course);
        CourseEnrollment::query()->insert(array_map(fn (int $id) => [
            'course_id' => $this->course->id, 'user_id' => $id, 'assignment_id' => $assignment->id,
            'due_date' => $this->due(1), 'status' => 'not_started', 'created_at' => $now, 'updated_at' => $now,
        ], range(20_001, 20_501)));

        $other = $this->makeCourse(CourseStatus::Published, ['title' => 'Ovens']);
        $this->enroll($this->makeUser(1), $other, dueDate: $this->due(1));

        $this->artisan('courses:send-reminders')->expectsOutputToContain('due soon: 502');

        $sent = collect($this->sent());
        $this->assertSame([500, 1], $sent->where('title', 'Due soon: Food safety')->map(fn ($s) => count($s['users']))->values()->all());
        $this->assertSame([[1]], $sent->where('title', 'Due soon: Ovens')->pluck('users')->values()->all());
    }

    public function test_a_dry_run_counts_and_touches_nothing(): void
    {
        $e = $this->enroll($this->makeUser(1), $this->course, dueDate: $this->due(-2));
        $this->enroll($this->makeUser(2), $this->course, dueDate: $this->due(1));

        $this->artisan('courses:send-reminders --dry-run')
            ->expectsOutputToContain('Would send')
            ->expectsOutputToContain('due soon: 1')
            ->expectsOutputToContain('overdue:  1')
            ->assertSuccessful();

        $this->assertSame(0, ToolboxOutboxEvent::query()->count());
        $this->assertNull($e->fresh()->reminded_overdue_at);
    }

    public function test_with_notifications_off_nothing_is_sent_or_used_up(): void
    {
        config(['toolbox.courses.notifications.enabled' => false]);
        $e = $this->enroll($this->makeUser(1), $this->course, dueDate: $this->due(-1));

        $this->artisan('courses:send-reminders')->expectsOutputToContain('nothing sent')->assertSuccessful();

        $this->assertSame(0, ToolboxOutboxEvent::query()->count());
        $this->assertNull($e->fresh()->reminded_overdue_at, 'not used up: it goes out once notifications are on');
    }

    public function test_it_is_scheduled_daily_at_eight_utc(): void
    {
        $events = collect(app(Schedule::class)->events())->map(fn ($e) => $e->command.' @ '.$e->expression);

        $this->assertTrue($events->contains(fn ($c) => str_contains($c, 'courses:send-reminders') && str_ends_with($c, '0 8 * * *')));
    }
}
