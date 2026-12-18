<?php

namespace Tests\Feature\Courses;

use App\Enums\CourseStatus;
use App\Models\Course;
use App\Models\CourseType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsCourseWorld;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * The course "Type" list (Meeting, Training, …) and a course's type: the list
 * itself, picking one, filtering by it, and showing it everywhere a course is.
 */
class CourseTypeTest extends TestCase
{
    use BuildsCourseWorld, FakesAuthServer, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('local');

        $this->buildCourseWorld();
        $this->fakeAuthServer($this->trainer);
    }

    public function test_types_are_added_listed_by_name_renamed_and_unique_ignoring_case(): void
    {
        $training = $this->postJson('/api/v1/course-types', ['name' => '  Training  '], $this->headers())
            ->assertCreated()->assertJsonPath('data.name', 'Training')->json('data.id');
        $this->postJson('/api/v1/course-types', ['name' => 'Meeting'], $this->headers())->assertCreated();

        $this->postJson('/api/v1/course-types', ['name' => 'training'], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->postJson('/api/v1/course-types', ['name' => '   '], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->postJson('/api/v1/course-types', ['name' => str_repeat('x', 41)], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('name');

        $this->getJson('/api/v1/course-types', $this->headers())->assertOk()
            ->assertExactJson(['data' => [
                ['id' => CourseType::query()->where('name', 'Meeting')->value('id'), 'name' => 'Meeting'],
                ['id' => $training, 'name' => 'Training'],
            ]]);

        $this->postJson("/api/v1/course-types/{$training}", ['name' => 'Meeting'], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->postJson("/api/v1/course-types/{$training}", ['name' => 'Onboarding'], $this->headers())
            ->assertOk()->assertJsonPath('data.name', 'Onboarding');

        $this->postJson('/api/v1/course-types/999', ['name' => 'X'], $this->headers())->assertNotFound();
        $this->deleteJson('/api/v1/course-types/999', [], $this->headers())->assertNotFound();
    }

    public function test_a_course_gets_a_type_on_create_and_update_and_null_clears_it(): void
    {
        $meeting = CourseType::query()->create(['name' => 'Meeting']);
        $training = CourseType::query()->create(['name' => 'Training']);

        $id = $this->postJson('/api/v1/courses', ['title' => 'Weekly sync', 'course_type_id' => $meeting->id], $this->headers())
            ->assertCreated()
            ->assertJsonPath('data.course_type', ['id' => $meeting->id, 'name' => 'Meeting'])
            ->json('data.id');

        $this->postJson("/api/v1/courses/{$id}", ['course_type_id' => $training->id], $this->headers())
            ->assertOk()->assertJsonPath('data.course_type.name', 'Training');

        // Not sending it keeps it.
        $this->postJson("/api/v1/courses/{$id}", ['title' => 'Weekly sync v2'], $this->headers())
            ->assertOk()->assertJsonPath('data.course_type.name', 'Training');

        $this->postJson("/api/v1/courses/{$id}", ['course_type_id' => null], $this->headers())
            ->assertOk()->assertJsonPath('data.course_type', null);

        $this->postJson('/api/v1/courses', ['title' => 'x', 'course_type_id' => 999], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('course_type_id');
    }

    public function test_a_deleted_type_leaves_the_list_cannot_be_picked_but_stays_on_its_courses(): void
    {
        $meeting = CourseType::query()->create(['name' => 'Meeting']);
        $other = $this->makeCourse(CourseStatus::Draft);
        $course = $this->makeCourse(CourseStatus::Draft, ['course_type_id' => $meeting->id]);

        $this->deleteJson("/api/v1/course-types/{$meeting->id}", [], $this->headers())->assertNoContent();

        $this->getJson('/api/v1/course-types', $this->headers())->assertExactJson(['data' => []]);

        // Its course still shows the name, and a form posting every field keeps it.
        $this->getJson("/api/v1/courses/{$course->id}", $this->headers())
            ->assertJsonPath('data.course_type', ['id' => $meeting->id, 'name' => 'Meeting']);
        $this->postJson("/api/v1/courses/{$course->id}", ['title' => 'Same', 'course_type_id' => $meeting->id], $this->headers())
            ->assertOk()->assertJsonPath('data.course_type.name', 'Meeting');

        // But no other course can newly pick it.
        $this->postJson("/api/v1/courses/{$other->id}", ['course_type_id' => $meeting->id], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('course_type_id');
        $this->postJson('/api/v1/courses', ['title' => 'x', 'course_type_id' => $meeting->id], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('course_type_id');

        // Adding the same name again brings that type back, with its courses.
        $this->postJson('/api/v1/course-types', ['name' => 'MEETING'], $this->headers())
            ->assertCreated()->assertJsonPath('data.id', $meeting->id)->assertJsonPath('data.name', 'MEETING');
    }

    public function test_the_list_filters_by_type(): void
    {
        $meeting = CourseType::query()->create(['name' => 'Meeting']);
        $a = $this->makeCourse(attributes: ['title' => 'A', 'course_type_id' => $meeting->id]);
        $this->makeCourse(attributes: ['title' => 'B']);

        $rows = $this->getJson("/api/v1/courses?course_type_id={$meeting->id}", $this->headers())->assertOk()->json('data');
        $this->assertSame([$a->id], array_column($rows, 'id'));
        $this->assertSame('Meeting', $rows[0]['course_type']['name']);

        $this->assertCount(2, $this->getJson('/api/v1/courses', $this->headers())->json('data'));
    }

    public function test_the_learner_and_the_reports_see_the_type(): void
    {
        $meeting = CourseType::query()->create(['name' => 'Meeting']);
        $course = $this->makeCourse(attributes: ['course_type_id' => $meeting->id]);
        $this->addVideoLesson($course);
        $learner = $this->makeUser(42, 'Carla');
        $this->enroll($learner, $course);

        $this->getJson("/api/v1/course-reports/{$course->id}", $this->headers())->assertOk()
            ->assertJsonPath('data.course.course_type.name', 'Meeting');
        $this->getJson("/api/v1/course-reports/{$course->id}/people/{$learner->id}", $this->headers())->assertOk()
            ->assertJsonPath('data.course.course_type.name', 'Meeting');
        $this->getJson("/api/v1/course-people/{$learner->id}", $this->headers())->assertOk()
            ->assertJsonPath('data.courses.0.course.course_type.name', 'Meeting');

        $this->fakeAuthServer($learner);
        $this->getJson('/api/v1/course-learning', $this->headers())->assertOk()
            ->assertJsonPath('data.to_do.0.course.course_type', ['id' => $meeting->id, 'name' => 'Meeting']);
        $this->getJson("/api/v1/course-learning/{$course->id}", $this->headers())->assertOk()
            ->assertJsonPath('data.course.course_type.name', 'Meeting');

        $this->assertNotNull(Course::query()->find($course->id)->course_type_id);
    }
}
