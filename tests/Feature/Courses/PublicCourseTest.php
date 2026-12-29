<?php

namespace Tests\Feature\Courses;

use App\Enums\CourseEnrollmentSource;
use App\Enums\CourseEnrollmentStatus;
use App\Enums\CourseStatus;
use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\CourseLesson;
use App\Models\ToolboxOutboxEvent;
use App\Models\User;
use App\Services\Courses\CourseReminderService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsCourseWorld;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * Public courses: in the course library for anyone signed in, started without
 * a due date (source `self`), reported apart from assigned people, and
 * announced to everyone.
 */
class PublicCourseTest extends TestCase
{
    use BuildsCourseWorld, FakesAuthServer, RefreshDatabase;

    private User $learner;

    private Course $public;

    private CourseLesson $first;

    private CourseLesson $second;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildCourseWorld();
        $this->learner = $this->makeUser(1, 'Amal');
        $this->grantStore($this->learner, $this->store->store_number);

        $this->public = $this->makeCourse(CourseStatus::Published, ['title' => 'Public one', 'is_public' => true]);
        $this->first = $this->addVideoLesson($this->public);
        $this->second = $this->addVideoLesson($this->public);
    }

    private function asLearner(): void
    {
        $this->fakeAuthServer($this->learner);
    }

    private function asTrainer(): void
    {
        $this->fakeAuthServer($this->trainer);
    }

    private function start(?Course $course = null): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/v1/course-library/'.($course ?? $this->public)->id.'/start', [], $this->headers());
    }

    // ── The library ───────────────────────────────────────────────────────

    public function test_existing_and_new_courses_are_private_by_default(): void
    {
        $course = $this->makeCourse();

        $this->assertFalse($course->fresh()->is_public);
        $this->assertTrue($course->fresh()->public_in_order);
    }

    public function test_the_library_lists_only_public_published_courses(): void
    {
        $this->makeCourse(CourseStatus::Published, ['title' => 'Private']);
        $this->makeCourse(CourseStatus::Draft, ['title' => 'Public draft', 'is_public' => true]);
        $this->makeCourse(CourseStatus::Archived, ['title' => 'Public archived', 'is_public' => true]);
        $this->asLearner();

        $this->getJson('/api/v1/course-library', $this->headers())
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.course.title', 'Public one')
            ->assertJsonPath('data.0.course.lessons_count', 2)
            ->assertJsonPath('data.0.enrollment', null);
    }

    public function test_starting_creates_a_self_enrollment_without_a_due_date_once(): void
    {
        $this->asLearner();

        $this->start()->assertCreated()
            ->assertJsonPath('data.created', true)
            ->assertJsonPath('data.enrollment.source', 'self')
            ->assertJsonPath('data.enrollment.due_date', null)
            ->assertJsonPath('data.enrollment.is_overdue', false);

        $this->start()->assertOk()->assertJsonPath('data.created', false);

        $e = CourseEnrollment::sole();
        $this->assertSame(CourseEnrollmentSource::Self_, $e->source);
        $this->assertNull($e->assignment_id);
        $this->assertNull($e->due_date);
        $this->assertSame('03795-00001', $e->store_code);
        $this->assertSame(2, $e->required_total);

        $this->getJson('/api/v1/course-library', $this->headers())
            ->assertJsonPath('data.0.enrollment.source', 'self');
    }

    public function test_a_course_not_in_the_library_cannot_be_started(): void
    {
        $private = $this->makeCourse();
        $draft = $this->makeCourse(CourseStatus::Draft, ['is_public' => true]);
        $this->asLearner();

        $this->start($private)->assertNotFound();
        $this->start($draft)->assertNotFound();
        $this->assertDatabaseCount('course_enrollments', 0);
    }

    public function test_starting_a_course_already_assigned_keeps_the_assignment(): void
    {
        $assigned = $this->enroll($this->learner, $this->public);
        $this->asLearner();

        $this->start()->assertOk()->assertJsonPath('data.enrollment.source', 'assigned');
        $this->assertSame(CourseEnrollmentSource::Assigned, $assigned->fresh()->source);
        $this->assertNotNull($assigned->fresh()->due_date);
    }

    public function test_a_cancelled_enrollment_comes_back_as_self_with_its_progress(): void
    {
        $e = $this->enroll($this->learner, $this->public, CourseEnrollmentStatus::Cancelled);
        $this->progressFor($e, $this->first, ['completed_at' => now(), 'percent' => 100]);
        $this->asLearner();

        $this->start()->assertOk();

        $e->refresh();
        $this->assertSame(CourseEnrollmentSource::Self_, $e->source);
        $this->assertNull($e->due_date);
        $this->assertNotSame(CourseEnrollmentStatus::Cancelled, $e->status);
        $this->assertSame(1, $e->required_done);
    }

    // ── Learning ──────────────────────────────────────────────────────────

    public function test_my_courses_shows_self_started_apart_from_to_do(): void
    {
        $other = $this->makeCourse(CourseStatus::Published, ['title' => 'Assigned one']);
        $this->addVideoLesson($other);
        $this->enroll($this->learner, $other);
        $this->asLearner();
        $this->start();

        $this->getJson('/api/v1/course-learning', $this->headers())
            ->assertOk()
            ->assertJsonCount(1, 'data.to_do')
            ->assertJsonPath('data.to_do.0.course.title', 'Assigned one')
            ->assertJsonCount(1, 'data.self_started')
            ->assertJsonPath('data.self_started.0.course.title', 'Public one')
            ->assertJsonPath('data.self_started.0.enrollment.due_date', null);
    }

    public function test_lessons_unlock_in_order_by_default(): void
    {
        $this->asLearner();
        $this->start();

        $this->getJson("/api/v1/course-learning/{$this->public->id}", $this->headers())
            ->assertOk()
            ->assertJsonPath('data.any_order', false)
            ->assertJsonPath('data.lessons.1.state', 'locked');
    }

    public function test_any_order_opens_every_lesson_for_self_started_only(): void
    {
        $this->public->update(['public_in_order' => false]);
        $assignedLearner = $this->makeUser(2, 'Basel');
        $this->enroll($assignedLearner, $this->public);

        $this->asLearner();
        $this->start();
        $this->getJson("/api/v1/course-learning/{$this->public->id}", $this->headers())
            ->assertJsonPath('data.any_order', true)
            ->assertJsonPath('data.lessons.1.state', 'open');

        // Assigned people always go in order.
        $this->assertSame('locked', app(\App\Services\Courses\LessonAccess::class)->states(
            CourseEnrollment::query()->where('user_id', 2)->sole(),
            CourseLesson::query()->where('course_id', $this->public->id)->orderBy('position')->get(),
            [],
        )[$this->second->id]['state']);
    }

    // ── Assigning over self, due dates, reminders ─────────────────────────

    public function test_assigning_someone_who_started_it_keeps_their_progress_and_adds_the_due_date(): void
    {
        $this->asTrainer();
        $self = $this->learnerStarts();
        $this->progressFor($self, $this->first, ['completed_at' => now(), 'percent' => 100]);
        $due = now('UTC')->addDays(10)->toDateString();

        $this->postJson("/api/v1/courses/{$this->public->id}/assignments", [
            'audience' => 'people', 'user_ids' => [$this->learner->id], 'due_date' => $due,
        ], $this->headers())->assertCreated()->assertJsonPath('data.new', 1);

        $e = CourseEnrollment::sole();
        $this->assertSame($self->id, $e->id);
        $this->assertSame(CourseEnrollmentSource::Assigned, $e->source);
        $this->assertSame($due, $e->due_date->toDateString());
        $this->assertNotNull($e->assignment_id);
        $this->assertSame(1, $e->lessonProgress()->count());
    }

    public function test_a_due_date_cannot_be_set_on_a_self_started_enrollment(): void
    {
        $this->asTrainer();
        $self = $this->learnerStarts();

        $this->postJson("/api/v1/course-enrollments/{$self->id}", ['due_date' => now('UTC')->addDay()->toDateString()], $this->headers())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('due_date');
    }

    public function test_reminders_skip_enrollments_without_a_due_date(): void
    {
        $this->learnerStarts();

        $today = CarbonImmutable::now('UTC');
        $reminders = app(CourseReminderService::class);
        $this->assertSame(0, $reminders->candidates(CourseReminderService::OVERDUE, $today->addYears(5))->count());
        $this->assertSame(0, $reminders->candidates(CourseReminderService::DUE_SOON, $today)->count());
    }

    // ── Reports ───────────────────────────────────────────────────────────

    public function test_reports_show_one_source_at_a_time_and_default_to_assigned(): void
    {
        $assigned = $this->makeUser(2, 'Basel');
        $this->enroll($assigned, $this->public, CourseEnrollmentStatus::NotStarted, now('UTC')->subDay()->toDateString());
        $this->learnerStarts();
        $this->asTrainer();

        $this->getJson("/api/v1/course-reports/{$this->public->id}", $this->headers())
            ->assertOk()
            ->assertJsonPath('data.source', 'assigned')
            ->assertJsonPath('data.source_counts', ['assigned' => 1, 'self' => 1])
            ->assertJsonPath('data.summary.assigned', 1)
            ->assertJsonPath('data.summary.overdue', 1)
            ->assertJsonCount(1, 'data.people.data')
            ->assertJsonPath('data.people.data.0.user.id', 2);

        $this->getJson("/api/v1/course-reports/{$this->public->id}?source=self", $this->headers())
            ->assertOk()
            ->assertJsonPath('data.source', 'self')
            ->assertJsonPath('data.summary.assigned', 1)
            ->assertJsonPath('data.summary.overdue', null)
            ->assertJsonPath('data.summary.on_time_percent', null)
            ->assertJsonCount(1, 'data.people.data')
            ->assertJsonPath('data.people.data.0.user.id', 1)
            ->assertJsonPath('data.people.data.0.source', 'self')
            ->assertJsonPath('data.people.data.0.due_date', null)
            ->assertJsonPath('data.people.data.0.completed_on_time', null);

        $this->getJson("/api/v1/course-reports/{$this->public->id}?source=self&status=overdue", $this->headers())
            ->assertUnprocessable();
    }

    public function test_the_export_is_per_source(): void
    {
        $this->learnerStarts();
        $this->asTrainer();

        $this->get("/api/v1/course-reports/{$this->public->id}/export?source=self", $this->headers())
            ->assertOk()
            ->assertDownload('course-'.$this->public->id.'-report-self-started-'.now('UTC')->format('Y-m-d').'.xlsx');
    }

    public function test_the_course_list_counts_assigned_and_self_started_apart(): void
    {
        $this->enroll($this->makeUser(2), $this->public);
        $this->learnerStarts();
        $this->asTrainer();

        $course = collect($this->getJson('/api/v1/courses?public=1', $this->headers())->assertOk()->json('data'))->sole();
        $this->assertTrue($course['is_public']);
        $this->assertSame(1, $course['counts']['assigned']);
        $this->assertSame(1, $course['counts']['self_started']);
    }

    public function test_person_courses_say_where_each_came_from(): void
    {
        $this->learnerStarts();
        $this->asTrainer();

        $this->getJson("/api/v1/course-people/{$this->learner->id}", $this->headers())
            ->assertOk()
            ->assertJsonPath('data.courses.0.source', 'self')
            ->assertJsonPath('data.courses.0.due_date', null);
    }

    // ── Admin and announcements ───────────────────────────────────────────

    public function test_the_builder_sets_public_and_order(): void
    {
        $this->asTrainer();
        $course = $this->makeCourse(CourseStatus::Draft);

        $this->postJson("/api/v1/courses/{$course->id}", ['is_public' => true, 'public_in_order' => false], $this->headers())
            ->assertOk()
            ->assertJsonPath('data.is_public', true)
            ->assertJsonPath('data.public_in_order', false);
    }

    public function test_publishing_a_public_course_announces_it_to_everyone_and_making_it_private_does_not_ring(): void
    {
        config(['toolbox.courses.notifications.enabled' => true]);
        $this->asTrainer();
        $course = $this->makeCourse(CourseStatus::Draft, ['is_public' => true]);
        $this->addVideoLesson($course);

        $this->postJson("/api/v1/courses/{$course->id}", ['status' => 'published'], $this->headers())->assertOk();
        $this->postJson("/api/v1/courses/{$course->id}", ['is_public' => false], $this->headers())->assertOk();

        $events = ToolboxOutboxEvent::query()->where('subject', 'notifications.v1.announcement.upsert')->orderBy('id')->get()
            ->map(fn ($e) => $e->payload['data'])->all();

        $this->assertCount(2, $events);
        $this->assertSame(['everyone', true, true, []], [$events[0]['audience'], $events[0]['notify'], $events[0]['is_active'], $events[0]['users']]);
        $this->assertSame(['users', false], [$events[1]['audience'], $events[1]['notify']]);
    }

    public function test_a_private_course_nobody_was_given_announces_nothing(): void
    {
        config(['toolbox.courses.notifications.enabled' => true]);
        $this->asTrainer();
        $course = $this->makeCourse(CourseStatus::Draft);
        $this->addVideoLesson($course);

        $this->postJson("/api/v1/courses/{$course->id}", ['status' => 'published'], $this->headers())->assertOk();

        $this->assertSame(0, ToolboxOutboxEvent::query()->count());
    }

    private function learnerStarts(): CourseEnrollment
    {
        app(\App\Services\Courses\CourseLibraryService::class)->start($this->learner, $this->public->id);

        return CourseEnrollment::query()->where('user_id', $this->learner->id)->sole();
    }
}
