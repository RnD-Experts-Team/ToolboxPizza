<?php

namespace Tests\Feature\Courses;

use App\Enums\CourseEnrollmentStatus;
use App\Enums\CourseStatus;
use App\Enums\QuizQuestionType;
use App\Models\Course;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsCourseWorld;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * Creating, editing, reading and listing courses - the admin's builder and
 * list screens (GET courses is also the reports overview).
 */
class CourseBuilderTest extends TestCase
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

    public function test_a_new_course_is_a_draft_with_its_cover_on_the_public_disk(): void
    {
        $response = $this->post('/api/v1/courses', [
            'title' => 'Opening checklist',
            'description' => 'Before the doors open.',
            'cover' => UploadedFile::fake()->image('cover.jpg', 640, 360),
        ], $this->headers());

        $response->assertCreated()
            ->assertJsonPath('data.title', 'Opening checklist')
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.allowed_transitions', ['published'])
            ->assertJsonPath('data.created_by.id', $this->trainer->id)
            ->assertJsonPath('data.lessons', [])
            ->assertJsonPath('data.counts.assigned', 0);

        $course = Course::query()->findOrFail($response->json('data.id'));
        Storage::disk('public')->assertExists($course->cover_path);
        $this->assertStringContainsString($course->cover_path, $response->json('data.cover_url'));
    }

    public function test_a_title_is_required_and_a_cover_must_be_a_raster_image(): void
    {
        $this->postJson('/api/v1/courses', [], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('title');

        $this->post('/api/v1/courses', [
            'title' => 'x',
            'cover' => UploadedFile::fake()->createWithContent('x.svg', '<svg onload="alert(1)"/>'),
        ], $this->headers())->assertUnprocessable()->assertJsonValidationErrors('cover');
    }

    public function test_an_update_changes_only_what_was_sent_and_replaces_the_cover(): void
    {
        $id = $this->post('/api/v1/courses', [
            'title' => 'Old', 'description' => 'Keep me',
            'cover' => UploadedFile::fake()->image('a.png'),
        ], $this->headers())->json('data.id');
        $oldCover = Course::query()->find($id)->cover_path;

        $this->post("/api/v1/courses/{$id}", [
            'title' => 'New',
            'cover' => UploadedFile::fake()->image('b.png'),
        ], $this->headers())->assertOk()
            ->assertJsonPath('data.title', 'New')
            ->assertJsonPath('data.description', 'Keep me');

        $course = Course::query()->find($id);
        Storage::disk('public')->assertMissing($oldCover);
        Storage::disk('public')->assertExists($course->cover_path);

        $this->postJson("/api/v1/courses/{$id}", ['remove_cover' => true], $this->headers())
            ->assertOk()->assertJsonPath('data.cover_url', null);
        Storage::disk('public')->assertMissing($course->cover_path);
    }

    public function test_a_failed_update_keeps_the_old_cover_and_drops_the_new_one(): void
    {
        $course = $this->makeCourse(CourseStatus::Draft, ['cover_path' => 'course-covers/old.png']);
        Storage::disk('public')->put('course-covers/old.png', 'x');

        // Publishing an empty course fails - the whole request rolls back.
        $this->post("/api/v1/courses/{$course->id}", [
            'cover' => UploadedFile::fake()->image('new.png'),
            'status' => 'published',
        ], $this->headers())->assertUnprocessable()->assertJsonPath('error.code', 'COURSE_NOT_READY');

        $this->assertSame('course-covers/old.png', $course->fresh()->cover_path);
        Storage::disk('public')->assertExists('course-covers/old.png');
        $this->assertSame(['course-covers/old.png'], Storage::disk('public')->allFiles('course-covers'));
    }

    public function test_show_has_everything_the_builder_screen_needs(): void
    {
        $course = $this->makeCourse(CourseStatus::Draft);
        $video = $this->addVideoLesson($course, 754);
        $quiz = $this->addQuizLesson($course, [
            [QuizQuestionType::Multiple, 2, [['A', true], ['B', false], ['C', true]]],
        ], required: false, passPercent: 70, maxAttempts: 2);

        $data = $this->getJson("/api/v1/courses/{$course->id}", $this->headers())->assertOk()->json('data');

        $this->assertSame([$video->id, $quiz->id], array_column($data['lessons'], 'id'));

        $v = $data['lessons'][0];
        $this->assertSame('video', $v['type']);
        $this->assertSame(754, $v['video']['duration_seconds']);
        $this->assertFalse($v['has_progress']);
        $this->assertStringContainsString('/api/media/course-videos/'.$video->video_id, $v['video']['stream_url']);
        $this->assertStringContainsString('signature=', $v['video']['stream_url']);

        $q = $data['lessons'][1];
        $this->assertFalse($q['is_required']);
        $this->assertSame(70, $q['quiz']['pass_percent']);
        $this->assertSame(2, $q['quiz']['max_attempts']);
        $this->assertSame(2, $q['quiz']['total_points']);
        $this->assertFalse($q['has_attempts']);
        // The ADMIN sees the right answers.
        $this->assertSame([true, false, true], array_column($q['quiz']['questions'][0]['options'], 'is_correct'));

        $this->assertSame(['chunk_size_bytes', 'min_chunk_bytes', 'max_chunks'], array_keys($data['upload']));
        $this->assertGreaterThanOrEqual(64 * 1024, $data['upload']['chunk_size_bytes']);
        $this->assertSame([], $data['assignments']);
    }

    public function test_an_unknown_course_is_404(): void
    {
        $this->getJson('/api/v1/courses/999', $this->headers())->assertNotFound();
        $this->postJson('/api/v1/courses/999', ['title' => 'x'], $this->headers())->assertNotFound();
    }

    public function test_the_list_filters_by_status_and_search(): void
    {
        $this->makeCourse(CourseStatus::Draft, ['title' => 'Draft safety']);
        $this->makeCourse(CourseStatus::Published, ['title' => 'Live safety']);
        $this->makeCourse(CourseStatus::Published, ['title' => 'Live ovens']);

        $this->getJson('/api/v1/courses?status=published', $this->headers())
            ->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/courses?search=safety', $this->headers())
            ->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/courses?status=published&search=oven', $this->headers())
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.title', 'Live ovens');
        // LIKE wildcards in a search are literal.
        $this->getJson('/api/v1/courses?search=%25', $this->headers())
            ->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/courses?status=deleted', $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('status');
    }

    public function test_list_counts_come_from_one_grouped_query_and_exclude_cancelled(): void
    {
        $a = $this->makeCourse(CourseStatus::Published, ['title' => 'A']);
        $b = $this->makeCourse(CourseStatus::Published, ['title' => 'B']);
        $yesterday = now('UTC')->subDay()->toDateString();

        $this->enroll($this->makeUser(1), $a, CourseEnrollmentStatus::NotStarted, $yesterday);
        $this->enroll($this->makeUser(2), $a, CourseEnrollmentStatus::InProgress);
        $this->enroll($this->makeUser(3), $a, CourseEnrollmentStatus::Completed, $yesterday);
        $this->enroll($this->makeUser(4), $a, CourseEnrollmentStatus::Cancelled, $yesterday);
        $this->enroll($this->makeUser(5), $b, CourseEnrollmentStatus::Completed);

        DB::enableQueryLog();
        $data = collect($this->getJson('/api/v1/courses', $this->headers())->assertOk()->json('data'))->keyBy('title');
        $enrollmentQueries = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'course_enrollments'));

        $this->assertCount(1, $enrollmentQueries, 'one counts query for the whole page');
        $this->assertSame(
            ['assigned' => 3, 'not_started' => 1, 'in_progress' => 1, 'completed' => 1, 'overdue' => 1, 'self_started' => 0],
            $data['A']['counts'],
        );
        $this->assertSame(1, $data['B']['counts']['completed']);
        $this->assertSame(1, $data['B']['counts']['assigned']);
    }

    public function test_a_store_narrows_the_list_and_its_counts(): void
    {
        $here = $this->makeCourse(CourseStatus::Published, ['title' => 'Here']);
        $this->makeCourse(CourseStatus::Published, ['title' => 'Elsewhere']);
        $other = $this->otherStore->store_number;

        $this->enroll($this->makeUser(1), $here, CourseEnrollmentStatus::NotStarted);
        $this->enroll($this->makeUser(2), $here, CourseEnrollmentStatus::Completed, storeCode: $other);

        $data = $this->getJson("/api/v1/courses?store={$other}", $this->headers())->assertOk()->json('data');

        $this->assertSame(['Here'], array_column($data, 'title'));
        $this->assertSame(1, $data[0]['counts']['assigned']);
        $this->assertSame(1, $data[0]['counts']['completed']);
        $this->assertSame(0, $data[0]['counts']['not_started']);
    }

    public function test_the_list_is_paginated_newest_change_first(): void
    {
        $old = $this->makeCourse(CourseStatus::Published, ['title' => 'Old']);
        $new = $this->makeCourse(CourseStatus::Published, ['title' => 'New']);
        Course::query()->whereKey($old->id)->update(['updated_at' => now()->subDay()]);

        $response = $this->getJson('/api/v1/courses?per_page=1', $this->headers())->assertOk();

        $response->assertJsonPath('data.0.id', $new->id)->assertJsonPath('total', 2)->assertJsonPath('per_page', 1);
    }
}
