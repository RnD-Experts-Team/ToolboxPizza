<?php

namespace Tests\Feature\Courses;

use App\Enums\CourseEnrollmentStatus;
use App\Enums\CourseStatus;
use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\CourseEnrollment;
use App\Models\ToolboxOutboxEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsCourseWorld;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * POST courses/{id}/assignments: preview, assign, re-assign. Duplicates are
 * impossible, cancelled people come back with their progress, and the people
 * newly given the course are notified.
 */
class CourseAssignmentTest extends TestCase
{
    use BuildsCourseWorld, FakesAuthServer, RefreshDatabase;

    private Course $course;

    private string $due;

    private string $downtown;

    private string $uptown;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildCourseWorld();
        $this->fakeAuthServer($this->trainer);

        $this->course = $this->makeCourse(CourseStatus::Published);
        $this->addVideoLesson($this->course);
        $this->addQuizLesson($this->course);
        $this->addVideoLesson($this->course, required: false);

        $this->due = now('UTC')->addDays(14)->toDateString();
        $this->downtown = $this->store->store_number;
        $this->uptown = $this->otherStore->store_number;
    }

    private function assign(array $body): TestResponse
    {
        return $this->postJson("/api/v1/courses/{$this->course->id}/assignments", $body + ['due_date' => $this->due], $this->headers());
    }

    private function staff(int $id, string $store, string $role = 'crew'): User
    {
        $user = $this->makeUser($id);
        $this->grantStore($user, $store, $role);

        return $user;
    }

    public function test_a_dry_run_previews_and_writes_nothing(): void
    {
        $this->staff(1, $this->downtown);
        $this->staff(2, $this->downtown);
        $cancelled = $this->staff(3, $this->downtown);
        $this->enroll($cancelled, $this->course, CourseEnrollmentStatus::Cancelled);
        $done = $this->staff(4, $this->downtown);
        $this->enroll($done, $this->course, CourseEnrollmentStatus::Completed);
        $enrollmentsBefore = CourseEnrollment::query()->count();
        $assignmentsBefore = CourseAssignment::query()->count();

        $this->assign(['audience' => 'stores', 'stores' => [$this->downtown], 'dry_run' => true])
            ->assertOk()
            ->assertExactJson(['data' => [
                'assignment_id' => null, 'reaches' => 4, 'new' => 2, 'already' => 1, 'reactivate' => 1, 'dry_run' => true,
            ]]);

        $this->assertSame($enrollmentsBefore, CourseEnrollment::query()->count());
        $this->assertSame($assignmentsBefore, CourseAssignment::query()->count());
    }

    public function test_assigning_by_store_creates_enrollments_with_the_matched_store(): void
    {
        $a = $this->staff(1, $this->downtown);
        $b = $this->staff(2, $this->uptown);

        $response = $this->assign(['audience' => 'stores', 'stores' => [$this->downtown, $this->uptown]])
            ->assertCreated()
            ->assertJsonPath('data.reaches', 2)
            ->assertJsonPath('data.new', 2);

        $assignment = CourseAssignment::query()->findOrFail($response->json('data.assignment_id'));
        $this->assertSame([$this->downtown, $this->uptown], $assignment->picked('store'));
        $this->assertNull($assignment->picked('user'));
        $this->assertSame(2, $assignment->created_count);
        $this->assertSame($this->trainer->id, $assignment->assigned_by);

        $ea = CourseEnrollment::query()->where('user_id', $a->id)->firstOrFail();
        $this->assertSame($this->downtown, $ea->store_code);
        $this->assertSame($this->due, $ea->due_date->toDateString());
        $this->assertSame(CourseEnrollmentStatus::NotStarted, $ea->status);
        $this->assertSame(2, $ea->required_total, 'the optional lesson is not counted');
        $this->assertSame($assignment->id, $ea->assignment_id);
        $this->assertSame($this->uptown, CourseEnrollment::query()->where('user_id', $b->id)->value('store_code'));
    }

    public function test_the_picks_are_kept_as_one_row_each(): void
    {
        $this->staff(1, $this->downtown, 'shift_manager');
        $this->staff(2, $this->uptown, 'crew');

        $a = $this->assign(['audience' => 'store_roles', 'roles' => ['shift_manager', 'crew'], 'stores' => [$this->downtown, $this->uptown]])
            ->assertCreated()->json('data.assignment_id');

        $rows = \App\Models\CourseAssignmentTarget::query()->where('assignment_id', $a)->orderBy('id')->get(['kind', 'value'])
            ->map(fn ($t) => $t->kind.':'.$t->value)->all();
        $this->assertSame(['store:03795-00001', 'store:03795-00002', 'role:shift_manager', 'role:crew'], $rows);

        // "Which assignments included Downtown?" is a plain query now.
        $this->assertSame([$a], \App\Models\CourseAssignmentTarget::query()
            ->where('kind', 'store')->where('value', $this->downtown)->pluck('assignment_id')->all());

        // The course screen's history keeps the same shape as before.
        $this->fakeAuthServer($this->trainer);
        $history = $this->getJson("/api/v1/courses/{$this->course->id}", $this->headers())->json('data.assignments.0');
        $this->assertSame(['03795-00001', '03795-00002'], $history['stores']);
        $this->assertSame(['shift_manager', 'crew'], $history['roles']);
        $this->assertNull($history['user_ids']);
    }

    public function test_store_matching_is_exact(): void
    {
        $this->staff(1, $this->downtown);
        $this->staff(2, 'all');                         // HQ grant: not "at" Downtown
        $this->grantStore($this->makeUser(3), $this->downtown, 'crew', active: false);
        $this->staff(4, $this->uptown);

        $this->assign(['audience' => 'stores', 'stores' => [$this->downtown]])
            ->assertCreated()->assertJsonPath('data.reaches', 1);

        $this->assertSame([1], CourseEnrollment::query()->pluck('user_id')->all());
    }

    public function test_store_roles_filter_by_role_and_no_stores_means_every_store(): void
    {
        $this->staff(1, $this->downtown, 'shift_manager');
        $this->staff(2, $this->downtown, 'crew');
        $this->staff(3, $this->uptown, 'shift_manager');
        $this->staff(4, 'all', 'shift_manager');

        $this->assign(['audience' => 'store_roles', 'roles' => ['shift_manager'], 'stores' => [$this->downtown], 'dry_run' => true])
            ->assertJsonPath('data.reaches', 1);

        $this->assign(['audience' => 'store_roles', 'roles' => ['shift_manager']])
            ->assertCreated()->assertJsonPath('data.reaches', 2);

        $this->assertEqualsCanonicalizing([1, 3], CourseEnrollment::query()->pluck('user_id')->all());
    }

    public function test_people_get_their_store_when_they_hold_exactly_one(): void
    {
        $one = $this->staff(1, $this->downtown);
        $two = $this->staff(2, $this->downtown);
        $this->grantStore($two, $this->uptown);
        $none = $this->makeUser(3);

        $this->assign(['audience' => 'people', 'user_ids' => [$one->id, $two->id, $none->id, 999999]])
            ->assertCreated()->assertJsonPath('data.reaches', 3);

        $this->assertSame($this->downtown, CourseEnrollment::query()->where('user_id', $one->id)->value('store_code'));
        $this->assertNull(CourseEnrollment::query()->where('user_id', $two->id)->value('store_code'));
        $this->assertNull(CourseEnrollment::query()->where('user_id', $none->id)->value('store_code'));
        $this->assertSame([1, 2, 3, 999999], CourseAssignment::query()->latest('id')->first()->picked('user'), 'kept as picked');
    }

    public function test_assigning_again_never_duplicates_or_resets_anyone(): void
    {
        $open = $this->staff(1, $this->downtown);
        $done = $this->staff(2, $this->downtown);
        $this->assign(['audience' => 'stores', 'stores' => [$this->downtown]])->assertCreated();
        CourseEnrollment::query()->where('user_id', $open->id)->update(['status' => 'in_progress', 'required_done' => 1]);
        CourseEnrollment::query()->where('user_id', $done->id)->update(['status' => 'completed', 'completed_at' => now()]);

        $later = now('UTC')->addDays(30)->toDateString();
        $this->postJson("/api/v1/courses/{$this->course->id}/assignments", [
            'audience' => 'stores', 'stores' => [$this->downtown], 'due_date' => $later,
        ], $this->headers())->assertCreated()
            ->assertJsonPath('data.new', 0)
            ->assertJsonPath('data.already', 2);

        $this->assertSame(2, CourseEnrollment::query()->count());
        $openRow = CourseEnrollment::query()->where('user_id', $open->id)->first();
        $this->assertSame(CourseEnrollmentStatus::InProgress, $openRow->status);
        $this->assertSame(1, $openRow->required_done);
        $this->assertSame($this->due, $openRow->due_date->toDateString(), 'due date unchanged');
        $this->assertSame(CourseEnrollmentStatus::Completed, CourseEnrollment::query()->where('user_id', $done->id)->value('status'));
    }

    public function test_a_cancelled_person_comes_back_with_their_progress(): void
    {
        $person = $this->staff(1, $this->downtown);
        $lessons = $this->course->lessons()->get();
        $enrollment = $this->enroll($person, $this->course, CourseEnrollmentStatus::Cancelled);
        $enrollment->update(['started_at' => now()->subWeek(), 'reminded_overdue_at' => now()]);
        $this->progressFor($enrollment, $lessons[0], ['completed_at' => now()->subWeek(), 'watched_seconds' => 590]);

        $this->assign(['audience' => 'people', 'user_ids' => [$person->id]])
            ->assertCreated()->assertJsonPath('data.reactivate', 1)->assertJsonPath('data.new', 0);

        $enrollment->refresh();
        $this->assertSame(CourseEnrollmentStatus::InProgress, $enrollment->status);
        $this->assertSame(1, $enrollment->required_done);
        $this->assertSame(50, $enrollment->progress_percent);
        $this->assertNull($enrollment->cancelled_at);
        $this->assertNull($enrollment->reminded_overdue_at);
        $this->assertSame($this->due, $enrollment->due_date->toDateString());
        $this->assertSame(590, $enrollment->lessonProgress()->first()->watched_seconds);
    }

    public function test_someone_who_had_finished_comes_back_finished_on_their_original_date(): void
    {
        $person = $this->staff(1, $this->downtown);
        $finishedOn = now()->subMonth()->startOfSecond();
        $enrollment = $this->enroll($person, $this->course, CourseEnrollmentStatus::Cancelled);
        $enrollment->update(['started_at' => now()->subMonths(2), 'completed_at' => $finishedOn]);
        foreach ($this->course->requiredLessons()->get() as $lesson) {
            $this->progressFor($enrollment, $lesson, ['completed_at' => $finishedOn]);
        }

        $this->assign(['audience' => 'people', 'user_ids' => [$person->id]])->assertCreated();

        $enrollment->refresh();
        $this->assertSame(CourseEnrollmentStatus::Completed, $enrollment->status);
        $this->assertTrue($enrollment->completed_at->equalTo($finishedOn), 'original completion date kept');

        // But if the course gained a required lesson since, the old date no longer applies.
        $other = $this->staff(2, $this->downtown);
        $e2 = $this->enroll($other, $this->course, CourseEnrollmentStatus::Cancelled);
        $e2->update(['started_at' => now()->subMonths(2), 'completed_at' => $finishedOn]);
        $this->progressFor($e2, $this->course->requiredLessons()->first(), ['completed_at' => $finishedOn]);

        $this->assign(['audience' => 'people', 'user_ids' => [$other->id]])->assertCreated();

        $e2->refresh();
        $this->assertSame(CourseEnrollmentStatus::InProgress, $e2->status);
        $this->assertNull($e2->completed_at);
    }

    public function test_only_a_published_course_can_be_assigned(): void
    {
        $this->staff(1, $this->downtown);

        foreach ([CourseStatus::Draft, CourseStatus::Archived] as $status) {
            $this->course->update(['status' => $status]);

            $this->assign(['audience' => 'stores', 'stores' => [$this->downtown], 'dry_run' => true])
                ->assertStatus(409)
                ->assertJsonPath('error.code', 'COURSE_NOT_PUBLISHED')
                ->assertJsonPath('error.status', $status->value);
        }

        $this->assertSame(0, CourseEnrollment::query()->count());
    }

    public function test_a_choice_that_reaches_nobody_is_refused(): void
    {
        $this->assign(['audience' => 'stores', 'stores' => [$this->uptown], 'dry_run' => true])
            ->assertOk()->assertJsonPath('data.reaches', 0);

        $this->assign(['audience' => 'stores', 'stores' => [$this->uptown]])
            ->assertUnprocessable()->assertJsonValidationErrors('audience');
    }

    public function test_the_choice_is_validated(): void
    {
        $this->assign(['audience' => 'people'])->assertUnprocessable()->assertJsonValidationErrors('user_ids');
        $this->assign(['audience' => 'stores', 'stores' => ['99999-99999']])->assertJsonValidationErrors('stores.0');
        $this->assign(['audience' => 'stores', 'stores' => [$this->downtown], 'user_ids' => [1]])->assertJsonValidationErrors('user_ids');
        $this->assign(['audience' => 'store_roles'])->assertJsonValidationErrors('roles');
        $this->assign(['audience' => 'everyone'])->assertJsonValidationErrors('audience');

        $this->postJson("/api/v1/courses/{$this->course->id}/assignments", [
            'audience' => 'stores', 'stores' => [$this->downtown], 'due_date' => now('UTC')->subDay()->toDateString(),
        ], $this->headers())->assertJsonValidationErrors('due_date');

        $this->postJson('/api/v1/courses/999/assignments', ['audience' => 'stores', 'stores' => [$this->downtown], 'due_date' => $this->due], $this->headers())
            ->assertNotFound();
    }

    public function test_new_and_returning_people_are_notified_but_not_the_admin_or_the_already_assigned(): void
    {
        config(['toolbox.courses.notifications.enabled' => true]);
        $newcomer = $this->staff(1, $this->downtown);
        $returning = $this->staff(2, $this->downtown);
        $this->enroll($returning, $this->course, CourseEnrollmentStatus::Cancelled);
        $already = $this->staff(3, $this->downtown);
        $this->enroll($already, $this->course, CourseEnrollmentStatus::InProgress);
        $this->grantStore($this->trainer, $this->downtown);   // the admin is in the store too

        $this->assign(['audience' => 'stores', 'stores' => [$this->downtown]])->assertCreated();

        $sent = ToolboxOutboxEvent::query()->sole();
        $users = $sent->payload['data']['users'];
        $this->assertEqualsCanonicalizing([$newcomer->id, $returning->id], array_column($users, 'id'));
        $this->assertSame('course_assigned', $users[0]['data']['type']);
        $this->assertStringContainsString($this->course->title, $users[0]['data']['title']);
        $this->assertSame("/toolbox/courses/{$this->course->id}", $users[0]['data']['action_url']);
    }

    public function test_notifications_go_out_five_hundred_people_per_envelope(): void
    {
        config(['toolbox.courses.notifications.enabled' => true]);
        $now = now();
        User::query()->insert(array_map(fn (int $id) => [
            'id' => $id, 'name' => "U{$id}", 'email' => "bulk{$id}@example.com", 'created_at' => $now, 'updated_at' => $now,
        ], range(10_001, 10_501)));

        $this->assign(['audience' => 'people', 'user_ids' => range(10_001, 10_501)])
            ->assertCreated()->assertJsonPath('data.new', 501);

        $this->assertSame(501, CourseEnrollment::query()->count());
        $this->assertSame([500, 1], ToolboxOutboxEvent::query()->orderBy('id')->get()->map(fn ($e) => count($e->payload['data']['users']))->all());
    }

    public function test_with_notifications_off_nothing_is_sent(): void
    {
        $this->staff(1, $this->downtown);

        $this->assign(['audience' => 'stores', 'stores' => [$this->downtown]])->assertCreated();

        $this->assertSame(0, ToolboxOutboxEvent::query()->count());
    }
}
