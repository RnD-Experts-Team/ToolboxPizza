<?php

namespace Tests\Feature\Courses;

use App\Enums\CourseEnrollmentStatus;
use App\Enums\CourseStatus;
use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\CourseLesson;
use App\Models\LessonProgress;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsCourseWorld;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * The anti-cheat heart of the module: the server, not the player, decides
 * which watched seconds count. No jumping ahead, nothing faster than real
 * time, completion at 90% and never undone.
 */
class LessonProgressTest extends TestCase
{
    use BuildsCourseWorld, FakesAuthServer, RefreshDatabase;

    private Course $course;

    private CourseLesson $video;

    private CourseEnrollment $enrollment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildCourseWorld();
        $learner = $this->makeUser(1, 'Learner');
        $this->fakeAuthServer($learner);

        $this->course = $this->makeCourse(CourseStatus::Published);
        $this->video = $this->addVideoLesson($this->course, durationSeconds: 100);
        $this->addQuizLesson($this->course);
        $this->enrollment = $this->enroll($learner, $this->course);
    }

    private function report(array $segments, float $position, ?CourseLesson $lesson = null): TestResponse
    {
        $lesson ??= $this->video;

        return $this->postJson(
            "/api/v1/lessons/{$lesson->id}/progress",
            ['segments' => $segments, 'position' => $position],
            $this->headers(),
        );
    }

    private function row(): LessonProgress
    {
        return LessonProgress::query()->where('enrollment_id', $this->enrollment->id)->where('lesson_id', $this->video->id)->firstOrFail();
    }

    /** Play started, then real time passes and the player reports it. */
    private function watch(int $from, int $to): TestResponse
    {
        $this->travel($to - $from)->seconds();

        return $this->report([[$from, $to]], $to);
    }

    public function test_the_play_report_starts_the_clock_and_marks_the_course_started(): void
    {
        $this->report([], 0)->assertOk()
            ->assertJsonPath('data.percent', 0)
            ->assertJsonPath('data.ignored_seconds', 0)
            ->assertJsonPath('data.course.status', 'in_progress');

        $this->assertNotNull($this->row()->last_progress_at);
        $this->enrollment->refresh();
        $this->assertSame(CourseEnrollmentStatus::InProgress, $this->enrollment->status);
        $this->assertNotNull($this->enrollment->started_at);
    }

    public function test_real_time_watching_is_credited_in_full(): void
    {
        $this->report([], 0);
        $this->watch(0, 30)->assertJsonPath('data.percent', 30)->assertJsonPath('data.ignored_seconds', 0);
        $this->watch(30, 60)->assertJsonPath('data.percent', 60)->assertJsonPath('data.max_position', 60);

        $this->assertSame(60, $this->row()->max_position);
        $this->assertSame(60, $this->row()->watched_seconds);
    }

    public function test_jumping_ahead_is_ignored(): void
    {
        $this->report([], 0);
        $this->watch(0, 30);

        $this->travel(30)->seconds();
        $this->report([[70, 100]], 100)
            ->assertJsonPath('data.ignored_seconds', 30)
            ->assertJsonPath('data.max_position', 30)
            ->assertJsonPath('data.percent', 30)
            ->assertJsonPath('data.resume_at', 30);
    }

    public function test_a_report_refused_entirely_does_not_spend_the_clock(): void
    {
        $this->report([], 0);
        $this->travel(30)->seconds();

        // Out of order: the later half arrives first and is refused as a jump...
        $this->report([[30, 60]], 60)->assertJsonPath('data.ignored_seconds', 30);
        // ...the genuine first half, just after, still has its 30 s of real time.
        $this->report([[0, 30]], 30)->assertJsonPath('data.ignored_seconds', 0)->assertJsonPath('data.max_position', 30);
    }

    public function test_each_refused_jump_or_speed_up_is_counted_for_the_report(): void
    {
        $this->report([], 0);
        $this->watch(0, 30);                                           // clean: counts nothing
        $this->assertSame([0, 0], [$this->row()->skip_attempts, $this->row()->ignored_seconds]);

        $this->travel(30)->seconds();
        $this->report([[70, 100]], 100);                               // a jump: 30 s refused
        $this->assertSame([1, 30], [$this->row()->skip_attempts, $this->row()->ignored_seconds]);

        $this->travel(10)->seconds();
        $this->report([[30, 60]], 60);                                 // 30 s claimed, 40 s of real time since the last credit: allowed
        $this->travel(5)->seconds();
        $this->report([[60, 90]], 90)->assertJsonPath('data.ignored_seconds', 20);   // 30 claimed in 5 s: 20 refused
        $this->assertSame([2, 50], [$this->row()->skip_attempts, $this->row()->ignored_seconds]);
    }

    public function test_rewatching_an_earlier_part_moves_nothing_and_is_not_a_skip(): void
    {
        $this->report([], 0);
        $this->watch(0, 40);
        $this->watch(0, 20);                                           // back to the start, at real time

        $this->assertSame(40, $this->row()->max_position);
        $this->assertSame(40, $this->row()->watched_seconds);
        $this->assertSame(0, $this->row()->skip_attempts);
    }

    public function test_resending_saved_seconds_after_lost_answers_never_freezes_the_progress(): void
    {
        $this->report([], 0);

        // Every report is saved but its answer never reaches the player, so each
        // one carries everything since the start again, plus the new 20 s.
        foreach ([20, 40, 60, 80] as $to) {
            $this->travel(20)->seconds();
            $this->report([[0, $to]], $to)
                ->assertJsonPath('data.ignored_seconds', 0)
                ->assertJsonPath('data.max_position', $to);
        }

        $this->assertSame([0, 0], [$this->row()->skip_attempts, $this->row()->ignored_seconds]);
    }

    public function test_resent_seconds_do_not_let_new_ones_go_faster_than_real_time(): void
    {
        $this->report([], 0);
        $this->watch(0, 30);

        // 30 saved seconds again plus 50 new ones, in 10 s: only 10 + 5 new ones count.
        $this->travel(10)->seconds();
        $this->report([[0, 80]], 80)
            ->assertJsonPath('data.max_position', 45)
            ->assertJsonPath('data.ignored_seconds', 35);
    }

    public function test_overlapping_segments_in_one_report_share_the_same_real_time(): void
    {
        $this->report([], 0);
        $this->travel(10)->seconds();

        $this->report([[0, 10], [1, 40], [2, 80]], 80)->assertJsonPath('data.max_position', 15);
    }

    public function test_time_spent_rewatching_cannot_be_saved_up_to_go_faster_later(): void
    {
        $this->report([], 0);
        $this->watch(0, 40);
        $this->watch(0, 30);                                           // 30 s of real time, spent on an old part

        $this->travel(5)->seconds();
        $this->report([[40, 80]], 80)->assertJsonPath('data.max_position', 50);   // 5 + 5, not 35 + 5
    }

    public function test_a_small_gap_within_the_tolerance_is_not_a_jump(): void
    {
        $this->report([], 0);
        $this->watch(0, 30);

        $this->travel(30)->seconds();
        // Starts 4 s past the furthest point (buffering, a report lost in flight).
        $this->report([[34, 64]], 64)->assertJsonPath('data.ignored_seconds', 0)->assertJsonPath('data.max_position', 64);
    }

    public function test_faster_than_real_time_is_cut_to_real_time(): void
    {
        $this->report([], 0);
        $this->travel(30)->seconds();

        // 2x speed: 60 s of video in 30 s - only 30 + 5 tolerance count.
        $this->report([[0, 60]], 60)
            ->assertJsonPath('data.ignored_seconds', 25)
            ->assertJsonPath('data.max_position', 35)
            ->assertJsonPath('data.resume_at', 35);
    }

    public function test_a_forged_report_cannot_complete_a_video_at_once(): void
    {
        $this->report([], 0);
        $this->travel(2)->seconds();

        $this->report([[0, 100]], 100)->assertJsonPath('data.completed', false)->assertJsonPath('data.percent', 7);
    }

    public function test_without_a_play_report_the_first_report_still_counts_up_to_the_grace(): void
    {
        // A normal 30 s first report is fully credited - no false "seek" after.
        $this->report([[0, 30]], 30)->assertJsonPath('data.ignored_seconds', 0);
        $this->watch(30, 60)->assertJsonPath('data.max_position', 60);

        // But a first report can never claim more than the grace (60 s).
        $long = $this->makeCourse(CourseStatus::Published);
        $other = $this->addVideoLesson($long, durationSeconds: 600);
        $this->enroll($this->authUser, $long);
        $this->postJson("/api/v1/lessons/{$other->id}/progress", ['segments' => [[0, 300]], 'position' => 300], $this->headers())
            ->assertOk()
            ->assertJsonPath('data.max_position', 60)
            ->assertJsonPath('data.ignored_seconds', 240);
    }

    public function test_watching_the_same_part_twice_counts_once(): void
    {
        $this->report([], 0);
        $this->watch(0, 30);
        $this->travel(30)->seconds();
        $this->report([[0, 30]], 30)->assertJsonPath('data.percent', 30);

        $this->assertSame(30, $this->row()->watched_seconds);
    }

    public function test_ninety_percent_completes_the_lesson_and_updates_the_enrollment(): void
    {
        $this->report([], 0);
        $this->watch(0, 45);
        $this->watch(45, 89)->assertJsonPath('data.completed', false);

        $this->watch(89, 90)
            ->assertJsonPath('data.completed', true)
            ->assertJsonPath('data.completed_now', true)
            ->assertJsonPath('data.next_lesson_id', $this->course->lessons()->get()[1]->id)
            ->assertJsonPath('data.course.required_done', 1)
            ->assertJsonPath('data.course.progress_percent', 50);

        $this->assertNotNull($this->row()->completed_at);
    }

    public function test_completion_is_never_undone(): void
    {
        $this->report([], 0);
        $this->watch(0, 50);
        $this->watch(50, 95);
        $completedAt = $this->row()->completed_at;

        // Rewatching from the start, or a report full of junk, changes nothing.
        $this->travel(10)->seconds();
        $this->report([[0, 10]], 10)->assertJsonPath('data.completed', true)->assertJsonPath('data.completed_now', false);
        $this->report([[500, 900]], 0)->assertJsonPath('data.completed', true);

        $this->assertTrue($this->row()->completed_at->equalTo($completedAt));
    }

    public function test_after_the_course_is_completed_only_the_resume_point_is_kept(): void
    {
        $this->enrollment->update(['status' => CourseEnrollmentStatus::Completed, 'completed_at' => now()]);

        $this->report([[0, 100]], 73)
            ->assertJsonPath('data.resume_at', 73)
            ->assertJsonPath('data.seek_limit', null)
            ->assertJsonPath('data.ignored_seconds', 0);

        $this->assertSame(0, $this->row()->max_position);
        $this->assertSame(0, $this->row()->watched_seconds);
    }

    public function test_a_lesson_after_an_unfinished_required_one_is_locked(): void
    {
        $quiz = $this->course->lessons()->get()[1];
        $third = $this->addVideoLesson($this->course);

        $this->report([], 0, $third)
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'LESSON_LOCKED')
            ->assertJsonPath('error.blocking_lesson_id', $this->video->id);

        // Finish the video: now the quiz blocks the third lesson.
        $this->progressFor($this->enrollment, $this->video, ['completed_at' => now()]);
        $this->report([], 0, $third)->assertJsonPath('error.blocking_lesson_id', $quiz->id);
    }

    public function test_an_optional_lesson_never_locks_what_comes_after(): void
    {
        $course = $this->makeCourse(CourseStatus::Published);
        $optional = $this->addVideoLesson($course, required: false);
        $after = $this->addVideoLesson($course);
        $this->enroll($this->authUser, $course);

        $this->postJson("/api/v1/lessons/{$after->id}/progress", ['segments' => [], 'position' => 0], $this->headers())
            ->assertOk();
        $this->assertNotNull($optional->id);
    }

    public function test_courses_and_lessons_the_learner_may_not_see_are_404(): void
    {
        $quiz = $this->course->lessons()->get()[1];
        $this->report([], 0, $quiz)->assertNotFound();

        $foreign = $this->addVideoLesson($this->makeCourse(CourseStatus::Published));
        $this->postJson("/api/v1/lessons/{$foreign->id}/progress", ['segments' => [], 'position' => 0], $this->headers())
            ->assertNotFound();

        $notMine = $this->makeCourse(CourseStatus::Published);
        $lesson = $this->addVideoLesson($notMine);
        $this->postJson("/api/v1/lessons/{$lesson->id}/progress", ['segments' => [], 'position' => 0], $this->headers())
            ->assertNotFound();

        $this->enrollment->update(['status' => CourseEnrollmentStatus::Cancelled]);
        $this->report([], 0)->assertNotFound();

        $this->enrollment->update(['status' => CourseEnrollmentStatus::InProgress]);
        $this->course->update(['status' => CourseStatus::Archived]);
        $this->report([], 0)->assertNotFound();
    }

    public function test_the_report_shape_is_validated_and_bad_segments_are_just_ignored(): void
    {
        $this->postJson("/api/v1/lessons/{$this->video->id}/progress", ['position' => 0], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('segments');
        $this->report(array_fill(0, 51, [0, 1]), 0)->assertUnprocessable()->assertJsonValidationErrors('segments');
        $this->report([[0, 1, 2]], 0)->assertUnprocessable();

        // Reversed or empty ranges are not errors - they simply count for nothing.
        $this->report([[30, 10], [5, 5]], 0)->assertOk()->assertJsonPath('data.percent', 0);
    }

    public function test_progress_runs_on_its_own_tight_limit_not_the_general_one(): void
    {
        $route = Route::getRoutes()->getByName('api.v1.lessons.progress.store');

        // The framework throttle, not the observe-only `throttle` alias.
        $this->assertContains(ThrottleRequests::class.':api-progress', $route->gatherMiddleware());
        $this->assertNotContains('throttle:api-progress', $route->gatherMiddleware());
        $this->assertNotContains('throttle:api-poll', $route->gatherMiddleware());
        $this->assertContains('throttle:api', $route->excludedMiddleware());
    }

    public function test_the_progress_limit_is_20_a_minute_and_5000_per_ip_with_no_target(): void
    {
        $limits = collect(RateLimiter::limiter('api-progress')(
            Request::create('/x', 'POST', server: ['HTTP_AUTHORIZATION' => 'Bearer 1|test-token'])
        ));

        $this->assertSame([20, 5000], $limits->pluck('maxAttempts')->all());
        // A `target:` key would not be enforced by the framework throttle.
        $this->assertSame([], $limits->filter(fn (Limit $l) => str_starts_with($l->key, 'target:'))->all());
    }

    public function test_a_flood_of_reports_is_429_before_it_reaches_pizzasys_even_with_throttle_enforce_off(): void
    {
        config(['app.throttle_enforce' => false]);

        foreach (range(1, 20) as $_) {
            $this->report([], 0)->assertOk();
        }
        $sent = count(Http::recorded());

        $this->report([], 0)->assertStatus(429)->assertHeader('Retry-After');

        // The throttled report never called the auth server.
        $this->assertCount($sent, Http::recorded());
    }

    public function test_a_report_while_another_is_running_is_429_and_never_waits(): void
    {
        $lock = Cache::lock("course-progress:{$this->authUser->id}:{$this->video->id}", 15);
        $this->assertTrue($lock->get());

        $this->report([], 0)
            ->assertStatus(429)
            ->assertHeader('Retry-After', '5')
            ->assertJsonStructure(['message']);

        $this->assertSame(0, $this->row_count());

        $lock->release();

        $this->report([], 0)->assertOk();
    }

    public function test_a_cache_that_is_down_skips_the_lock_and_the_report_still_goes_through(): void
    {
        $lock = \Mockery::mock(\Illuminate\Contracts\Cache\Lock::class);
        $lock->shouldReceive('get')->andThrow(new \RuntimeException('redis down'));
        $lock->shouldNotReceive('release');
        Cache::partialMock()->shouldReceive('lock')->andReturn($lock);

        $this->report([], 0)->assertOk();
        $this->assertSame(1, $this->row_count());
    }

    public function test_the_report_lock_is_released_even_when_the_report_is_refused(): void
    {
        $this->postJson('/api/v1/lessons/999999/progress', ['segments' => [], 'position' => 0], $this->headers())->assertNotFound();

        // Not left held: a good report straight after is served.
        $this->report([], 0)->assertOk();
        $this->report([], 0)->assertOk();
    }

    private function row_count(): int
    {
        return LessonProgress::query()->where('enrollment_id', $this->enrollment->id)->count();
    }
}
