<?php

namespace Tests\Feature\Courses;

use App\Enums\CourseEnrollmentStatus;
use App\Enums\CourseStatus;
use App\Models\Course;
use App\Models\ToolboxOutboxEvent;
use App\Models\User;
use App\Services\Courses\CourseReminderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsCourseWorld;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * A course reaches its assigned people as an announcement (NotificationsPizza
 * announcement.upsert / announcement.recipients.remove), not as a bell
 * notification: given on assignment, withdrawn on unassign, refreshed when the
 * course changes. The reminders stay notifications.
 */
class CourseAnnouncementTest extends TestCase
{
    use BuildsCourseWorld, FakesAuthServer, RefreshDatabase;

    private Course $course;

    private string $due;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildCourseWorld();
        $this->fakeAuthServer($this->trainer);
        config(['toolbox.courses.notifications.enabled' => true]);

        $this->course = $this->makeCourse(CourseStatus::Published, ['title' => 'Food safety basics', 'description' => "Wash hands,\ncheck temperatures."]);
        $this->addVideoLesson($this->course);
        $this->addQuizLesson($this->course);

        $this->due = now('UTC')->addDays(14)->toDateString();
    }

    /** @return array<int, array{subject: string, data: array<string, mixed>}> */
    private function events(): array
    {
        return ToolboxOutboxEvent::query()->orderBy('id')->get()
            ->map(fn (ToolboxOutboxEvent $e) => ['subject' => $e->subject, 'data' => $e->payload['data']])->all();
    }

    private function assign(array $userIds, array $extra = []): void
    {
        $this->postJson("/api/v1/courses/{$this->course->id}/assignments", [
            'audience' => 'people', 'user_ids' => $userIds, 'due_date' => $this->due,
        ] + $extra, $this->headers())->assertCreated();
    }

    private function editCourse(array $body): void
    {
        $this->postJson("/api/v1/courses/{$this->course->id}", $body, $this->headers())->assertOk();
    }

    public function test_assigning_announces_the_course_to_exactly_the_newly_enrolled_people(): void
    {
        $newcomer = $this->makeUser(1);
        $returning = $this->makeUser(2);
        $this->enroll($returning, $this->course, CourseEnrollmentStatus::Cancelled);
        $already = $this->makeUser(3);
        $this->enroll($already, $this->course, CourseEnrollmentStatus::InProgress);

        $before = (int) floor(microtime(true) * 1000);
        $this->assign([$newcomer->id, $returning->id, $already->id, $this->trainer->id]);
        $after = (int) floor(microtime(true) * 1000);

        $events = $this->events();
        $this->assertCount(1, $events);
        $this->assertSame('notifications.v1.announcement.upsert', $events[0]['subject']);
        $data = $events[0]['data'];
        $this->assertSame([
            'source' => 'toolbox.course',
            'source_ref' => (string) $this->course->id,
            'type' => 'Courses',
            'title' => 'Food safety basics',
            // One announcement for everyone: no due date in it.
            'body' => 'Wash hands, check temperatures.',
            'action_label' => 'Open course',
            'action_url' => "/dashboard/courses/{$this->course->id}",
            'is_active' => true,
            'audience' => 'users',
            'notify' => true,
        ], array_diff_key($data, ['users' => 1, 'version' => 1]));
        $this->assertIsInt($data['version']);
        $this->assertGreaterThanOrEqual($before, $data['version']);
        $this->assertLessThanOrEqual($after, $data['version']);
        // The already-assigned are not in it; the admin who assigned it to themselves is (a learner now).
        $this->assertEqualsCanonicalizing([$newcomer->id, $returning->id, $this->trainer->id], $data['users']);
    }

    public function test_assigning_with_announce_false_publishes_no_upsert(): void
    {
        $this->assign([$this->makeUser(1)->id], ['announce' => false]);

        $this->assertSame([], $this->events());
        $this->assertSame(1, $this->course->enrollments()->count());
    }

    public function test_announce_true_and_the_default_both_announce(): void
    {
        $this->assign([$this->makeUser(1)->id], ['announce' => true]);
        $this->assign([$this->makeUser(2)->id]);

        $events = $this->events();
        $this->assertCount(2, $events);
        $this->assertSame('notifications.v1.announcement.upsert', $events[0]['subject']);
        $this->assertSame('notifications.v1.announcement.upsert', $events[1]['subject']);
    }

    public function test_announce_must_be_a_boolean(): void
    {
        $this->postJson("/api/v1/courses/{$this->course->id}/assignments", [
            'audience' => 'people', 'user_ids' => [$this->makeUser(1)->id], 'due_date' => $this->due, 'announce' => 'maybe',
        ], $this->headers())->assertUnprocessable()->assertJsonValidationErrors('announce');
    }

    public function test_the_action_url_is_built_from_config(): void
    {
        config(['toolbox.courses.action_url' => '/somewhere/']);

        $this->assign([$this->makeUser(1)->id]);

        $this->assertSame("/somewhere/{$this->course->id}", $this->events()[0]['data']['action_url']);
    }

    public function test_an_empty_description_falls_back_to_a_default_body(): void
    {
        $this->course->update(['description' => '<p> </p>']);

        $this->assign([$this->makeUser(1)->id]);

        $this->assertSame('Open the course to get started.', $this->events()[0]['data']['body']);
    }

    public function test_the_type_name_is_the_announcements_type(): void
    {
        $typeId = $this->postJson('/api/v1/course-types', ['name' => 'Meeting'], $this->headers())->assertCreated()->json('data.id');
        $this->course->update(['course_type_id' => $typeId]);

        $this->assign([$this->makeUser(1)->id]);

        $this->assertSame('Meeting', $this->events()[0]['data']['type']);
        $this->assertSame('Open Meeting', $this->events()[0]['data']['action_label']);
    }

    public function test_a_long_description_is_cut_and_markup_is_dropped(): void
    {
        $this->course->update(['description' => '<b>'.str_repeat('word ', 100).'</b>']);

        $this->assign([$this->makeUser(1)->id]);

        $body = $this->events()[0]['data']['body'];
        $this->assertStringNotContainsString('<', $body);
        $this->assertLessThanOrEqual(200 + 3, mb_strlen($body));
        $this->assertStringStartsWith('word word', $body);
    }

    public function test_five_hundred_people_per_event(): void
    {
        $now = now();
        User::query()->insert(array_map(fn (int $id) => [
            'id' => $id, 'name' => "U{$id}", 'email' => "bulk{$id}@example.com", 'created_at' => $now, 'updated_at' => $now,
        ], range(10_001, 10_501)));

        $this->assign(range(10_001, 10_501));

        $this->assertSame([500, 1], array_map(fn ($e) => count($e['data']['users']), $this->events()));
    }

    public function test_assigning_is_not_a_bell_notification_any_more(): void
    {
        $this->assign([$this->makeUser(1)->id]);

        $this->assertSame([], ToolboxOutboxEvent::query()->where('subject', 'notifications.v1.notification.send')->pluck('id')->all());
    }

    public function test_unassigning_removes_that_person_from_the_announcement(): void
    {
        $started = $this->enroll($this->makeUser(1), $this->course, CourseEnrollmentStatus::NotStarted);
        $other = $this->enroll($this->makeUser(2), $this->course, CourseEnrollmentStatus::NotStarted);

        $this->deleteJson("/api/v1/course-enrollments/{$started->id}", [], $this->headers())->assertOk();

        $events = $this->events();
        $this->assertCount(1, $events);
        $this->assertSame('notifications.v1.announcement.recipients.remove', $events[0]['subject']);
        $this->assertSame([
            'source' => 'toolbox.course',
            'source_ref' => (string) $this->course->id,
            'users' => [$started->user_id],
        ], array_diff_key($events[0]['data'], ['version' => 1]));
        $this->assertIsInt($events[0]['data']['version']);
        $this->assertNotContains($other->user_id, $events[0]['data']['users']);
    }

    public function test_a_cancelled_enrollment_is_removed_too(): void
    {
        $enrollment = $this->enroll($this->makeUser(1), $this->course, CourseEnrollmentStatus::InProgress);

        $this->deleteJson("/api/v1/course-enrollments/{$enrollment->id}", [], $this->headers())
            ->assertOk()->assertJsonPath('data.result', 'cancelled');

        $this->assertSame('notifications.v1.announcement.recipients.remove', $this->events()[0]['subject']);
    }

    public function test_changing_title_description_type_or_state_refreshes_it_for_nobody_new(): void
    {
        $this->enroll($this->makeUser(1), $this->course);
        $typeId = $this->postJson('/api/v1/course-types', ['name' => 'Training'], $this->headers())->assertCreated()->json('data.id');

        $this->editCourse(['course_type_id' => $typeId]);
        $this->editCourse(['title' => 'Food safety, updated']);
        $this->editCourse(['description' => 'New text']);
        $this->editCourse(['status' => 'archived']);
        $this->editCourse(['status' => 'published']);

        $events = $this->events();
        $this->assertCount(5, $events);
        foreach ($events as $event) {
            $this->assertSame('notifications.v1.announcement.upsert', $event['subject']);
            $this->assertSame([], $event['data']['users']);
            $this->assertSame((string) $this->course->id, $event['data']['source_ref']);
        }
        $this->assertSame('Training', $events[0]['data']['type']);
        $this->assertSame('Food safety, updated', $events[1]['data']['title']);
        $this->assertSame('New text', substr($events[2]['data']['body'], -8));
        // Archiving hides it for everyone; restoring shows it again.
        $this->assertFalse($events[3]['data']['is_active']);
        $this->assertTrue($events[4]['data']['is_active']);
    }

    public function test_an_unrelated_edit_or_a_course_nobody_has_publishes_nothing(): void
    {
        $this->editCourse(['title' => 'Nobody has this yet']);
        $this->assertSame([], $this->events());

        $this->enroll($this->makeUser(1), $this->course);
        // The same title again: nothing the announcement shows changed.
        $this->editCourse(['title' => 'Nobody has this yet']);
        $this->assertSame([], $this->events());
    }

    public function test_renaming_a_type_refreshes_the_announced_courses_of_it(): void
    {
        $typeId = $this->postJson('/api/v1/course-types', ['name' => 'Training'], $this->headers())->assertCreated()->json('data.id');
        $this->course->update(['course_type_id' => $typeId]);
        $this->enroll($this->makeUser(1), $this->course);
        $unannounced = $this->makeCourse(CourseStatus::Draft, ['course_type_id' => $typeId]);

        $this->postJson("/api/v1/course-types/{$typeId}", ['name' => 'Onboarding'], $this->headers())->assertOk();

        $events = $this->events();
        $this->assertCount(1, $events);
        $this->assertSame('Onboarding', $events[0]['data']['type']);
        $this->assertSame((string) $this->course->id, $events[0]['data']['source_ref']);
        $this->assertNotSame((string) $unannounced->id, $events[0]['data']['source_ref']);
    }

    public function test_adding_a_deleted_type_back_with_other_casing_refreshes_its_courses(): void
    {
        $typeId = $this->postJson('/api/v1/course-types', ['name' => 'Training'], $this->headers())->assertCreated()->json('data.id');
        $this->course->update(['course_type_id' => $typeId]);
        $this->enroll($this->makeUser(1), $this->course);
        $this->deleteJson("/api/v1/course-types/{$typeId}", [], $this->headers())->assertNoContent();

        $this->postJson('/api/v1/course-types', ['name' => 'TRAINING'], $this->headers())->assertCreated();

        $events = $this->events();
        $this->assertCount(1, $events);
        $this->assertSame('TRAINING', $events[0]['data']['type']);
        $this->assertSame((string) $this->course->id, $events[0]['data']['source_ref']);
    }

    public function test_announce_publishes_a_silent_upsert_per_500_enrolled_people_of_only_the_named_courses(): void
    {
        $now = now();
        User::query()->insert(array_map(fn (int $id) => [
            'id' => $id, 'name' => "U{$id}", 'email' => "bulk{$id}@example.com", 'created_at' => $now, 'updated_at' => $now,
        ], range(10_001, 10_501)));
        foreach (range(10_001, 10_501) as $id) {
            $this->enroll(User::query()->findOrFail($id), $this->course);
        }
        $this->enroll($this->makeUser(1), $this->course, CourseEnrollmentStatus::Cancelled);
        // Not announced: archived, a course nobody has, and one that is enrolled but not named.
        $archived = $this->makeCourse(CourseStatus::Archived);
        $this->enroll($this->makeUser(2), $archived);
        $empty = $this->makeCourse(CourseStatus::Published);
        $unnamed = $this->makeCourse(CourseStatus::Published);
        $this->enroll($this->makeUser(3), $unnamed);

        $this->artisan('courses:announce', ['course' => [$this->course->id, $archived->id, $empty->id]])->assertSuccessful()
            ->expectsOutputToContain('1 course(s) to 501 enrolled user(s) in 2 event(s)');

        $events = $this->events();
        $this->assertSame([500, 1], array_map(fn ($e) => count($e['data']['users']), $events));
        foreach ($events as $event) {
            $this->assertSame('notifications.v1.announcement.upsert', $event['subject']);
            $this->assertFalse($event['data']['notify']);
            $this->assertSame((string) $this->course->id, $event['data']['source_ref']);
            $this->assertNotContains(1, $event['data']['users']);
        }

        // Again: the same events (the receiver upserts), nothing else.
        $this->artisan('courses:announce', ['course' => [$this->course->id]])->assertSuccessful();
        $this->assertCount(4, $this->events());
    }

    public function test_announce_with_notifications_off_publishes_nothing(): void
    {
        $this->enroll($this->makeUser(1), $this->course);
        config(['toolbox.courses.notifications.enabled' => false]);

        $this->artisan('courses:announce', ['course' => [$this->course->id]])->assertSuccessful();

        $this->assertSame(0, ToolboxOutboxEvent::query()->count());
    }

    public function test_announce_requires_course_ids(): void
    {
        $this->enroll($this->makeUser(1), $this->course);

        $this->expectException(\Symfony\Component\Console\Exception\RuntimeException::class);
        $this->expectExceptionMessage('Not enough arguments (missing: "course")');

        $this->artisan('courses:announce');
    }

    public function test_with_notifications_off_nothing_is_published(): void
    {
        config(['toolbox.courses.notifications.enabled' => false]);
        $enrollment = $this->enroll($this->makeUser(1), $this->course);

        $this->assign([$this->makeUser(2)->id]);
        $this->editCourse(['title' => 'Changed']);
        $this->deleteJson("/api/v1/course-enrollments/{$enrollment->id}", [], $this->headers())->assertOk();

        $this->assertSame(0, ToolboxOutboxEvent::query()->count());
    }

    public function test_the_reminders_are_still_bell_notifications(): void
    {
        config(['toolbox.courses.reminder_days_before' => 2]);
        $learner = $this->makeUser(1);
        $this->enroll($learner, $this->course, dueDate: now('UTC')->addDay()->toDateString());

        app(CourseReminderService::class)->run();

        $events = $this->events();
        $this->assertCount(1, $events);
        $this->assertSame('notifications.v1.notification.send', $events[0]['subject']);
        $this->assertSame('course_due_soon', $events[0]['data']['users'][0]['data']['type']);
        $this->assertSame($learner->id, $events[0]['data']['users'][0]['id']);
    }
}
