<?php

namespace Tests\Feature\Courses;

use App\Enums\CourseEnrollmentStatus;
use App\Enums\CourseStatus;
use App\Enums\QuizQuestionType;
use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\CourseLesson;
use App\Models\LessonProgress;
use App\Models\QuizAttempt;
use App\Models\QuizAttemptAnswer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsCourseWorld;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * Quiz attempts: scoring, the limit, idempotent resubmit, and the rule that
 * right answers are hidden until passed or out of attempts.
 */
class QuizAttemptTest extends TestCase
{
    use BuildsCourseWorld, FakesAuthServer, RefreshDatabase;

    private Course $course;

    private CourseLesson $quiz;

    private CourseEnrollment $enrollment;

    /** @var array<int, int> question id => right option id (single) */
    private array $right = [];

    /** @var array<int, int> question id => a wrong option id */
    private array $wrong = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildCourseWorld();
        $this->fakeAuthServer($this->makeUser(1, 'Learner'));

        $this->course = $this->makeCourse(CourseStatus::Published);
        // Two single-choice questions, 1 point each, pass 80 %, 2 attempts.
        $this->quiz = $this->addQuizLesson($this->course, [
            [QuizQuestionType::Single, 1, [['Right', true], ['Wrong', false]]],
            [QuizQuestionType::Single, 1, [['Wrong', false], ['Right', true]]],
        ], maxAttempts: 2);
        $this->enrollment = $this->enroll($this->authUser, $this->course);

        foreach ($this->quiz->questions()->with('options')->get() as $q) {
            $this->right[$q->id] = $q->options->firstWhere('is_correct', true)->id;
            $this->wrong[$q->id] = $q->options->firstWhere('is_correct', false)->id;
        }
    }

    /**
     * A new attempt, a minute after the last one - past the resend window, so
     * the same answers again are a real second try. send() is the instant retry.
     */
    private function attempt(array $answers, ?CourseLesson $lesson = null): TestResponse
    {
        $this->travel(1)->minutes();

        return $this->send($answers, $lesson);
    }

    private function send(array $answers, ?CourseLesson $lesson = null): TestResponse
    {
        $lesson ??= $this->quiz;

        return $this->postJson("/api/v1/lessons/{$lesson->id}/quiz-attempts", ['answers' => $answers], $this->headers());
    }

    private function allRight(): array
    {
        return array_map(fn (int $id) => [$id], $this->right);
    }

    private function allWrong(): array
    {
        return array_map(fn (int $id) => [$id], $this->wrong);
    }

    public function test_passing_completes_the_quiz_and_reveals_the_answers(): void
    {
        $this->attempt($this->allRight())->assertCreated()
            ->assertJsonPath('data.score', 100)
            ->assertJsonPath('data.passed', true)
            ->assertJsonPath('data.completed', true)
            ->assertJsonPath('data.attempts_used', 1)
            ->assertJsonPath('data.correct_options', array_map(fn ($id) => [$id], $this->right))
            ->assertJsonPath('data.course.status', 'completed');

        $this->enrollment->refresh();
        $this->assertSame(CourseEnrollmentStatus::Completed, $this->enrollment->status);
        $this->assertSame(100.0, $this->enrollment->quiz_score);
        $this->assertNotNull($this->enrollment->completed_at);
    }

    public function test_failing_hides_the_answers_while_attempts_remain(): void
    {
        $this->attempt($this->allWrong())->assertCreated()
            ->assertJsonPath('data.score', 0)
            ->assertJsonPath('data.passed', false)
            ->assertJsonPath('data.attempts_left', 1)
            ->assertJsonPath('data.correct_options', null)
            ->assertJsonPath('data.course.status', 'in_progress');
    }

    public function test_the_last_failed_attempt_reveals_the_answers_and_then_the_door_closes(): void
    {
        $this->attempt($this->allWrong());
        $one = array_slice($this->allRight(), 0, 1, true);   // 50 %: still a fail

        $this->attempt($one)
            ->assertJsonPath('data.score', 50)
            ->assertJsonPath('data.attempts_left', 0)
            ->assertJsonPath('data.correct_options', array_map(fn ($id) => [$id], $this->right));

        $this->attempt($this->allRight())
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'QUIZ_NO_ATTEMPTS_LEFT')
            ->assertJsonPath('error.allowed', 2);

        $this->assertSame(50.0, LessonProgress::query()->where('lesson_id', $this->quiz->id)->value('best_score'));
    }

    public function test_an_extra_attempt_from_hq_opens_one_more_try(): void
    {
        $this->attempt($this->allWrong());
        $this->attempt($this->allWrong());
        LessonProgress::query()->where('lesson_id', $this->quiz->id)->increment('extra_attempts');

        $this->attempt($this->allRight())->assertCreated()->assertJsonPath('data.passed', true);
    }

    public function test_the_server_numbers_the_attempts(): void
    {
        $this->attempt($this->allWrong())->assertCreated()->assertJsonPath('data.attempt_no', 1);
        $this->attempt($this->allRight())->assertCreated()->assertJsonPath('data.attempt_no', 2);

        $this->assertSame([1, 2], QuizAttempt::query()->orderBy('id')->pluck('attempt_no')->all());
    }

    public function test_the_same_answers_sent_again_at_once_return_the_stored_result(): void
    {
        $this->attempt($this->allWrong())->assertCreated();

        // A retry after a timeout: same answers within the window, same attempt.
        $this->send($this->allWrong())->assertOk()
            ->assertJsonPath('data.resent', true)
            ->assertJsonPath('data.attempt_no', 1)
            ->assertJsonPath('data.score', 0)
            ->assertJsonPath('data.attempts_used', 1);

        // The order of questions and options in the body does not matter.
        $this->send(array_reverse($this->allWrong(), true))->assertOk()->assertJsonPath('data.resent', true);

        $this->assertSame(1, QuizAttempt::query()->count());
    }

    public function test_different_answers_at_once_are_a_new_attempt(): void
    {
        $this->attempt($this->allWrong())->assertCreated();

        $this->send($this->allRight())->assertCreated()
            ->assertJsonPath('data.attempt_no', 2)
            ->assertJsonPath('data.passed', true);

        $this->assertSame(2, QuizAttempt::query()->count());
    }

    public function test_the_same_answers_after_the_window_are_a_new_attempt(): void
    {
        $this->attempt($this->allWrong())->assertCreated();

        $this->travel(config('toolbox.courses.quiz_resend_window_seconds') + 1)->seconds();
        $this->send($this->allWrong())->assertCreated()->assertJsonPath('data.attempt_no', 2);
    }

    public function test_a_resend_of_the_last_attempt_still_answers_when_no_attempts_are_left(): void
    {
        $this->attempt($this->allWrong());
        $this->attempt($this->allWrong())->assertJsonPath('data.attempts_left', 0);

        // The reply to the last try got lost: the retry gets it, not a 409.
        $this->send($this->allWrong())->assertOk()->assertJsonPath('data.resent', true)->assertJsonPath('data.attempt_no', 2);
    }

    public function test_a_passed_quiz_cannot_be_taken_again(): void
    {
        $this->attempt($this->allRight());

        $this->attempt($this->allRight())->assertStatus(409)->assertJsonPath('error.code', 'QUIZ_ALREADY_PASSED');
    }

    public function test_multiple_choice_partial_credit_through_the_api(): void
    {
        $course = $this->makeCourse(CourseStatus::Published);
        $quiz = $this->addQuizLesson($course, [
            [QuizQuestionType::Multiple, 3, [['A', true], ['B', true], ['C', true], ['D', false]]],
        ], passPercent: 60);
        $this->enroll($this->authUser, $course);
        $ids = $quiz->questions()->first()->options()->pluck('id')->all();

        $this->postJson("/api/v1/lessons/{$quiz->id}/quiz-attempts", [
            'answers' => [$quiz->questions()->first()->id => [$ids[0], $ids[1], $ids[3]]],
        ], $this->headers())->assertCreated()
            ->assertJsonPath('data.score', 33.33)   // (2 right − 1 wrong) / 3
            ->assertJsonPath('data.passed', false);
    }

    public function test_answers_are_stored_cleaned(): void
    {
        $q = array_key_first($this->right);

        $this->attempt([$q => [$this->right[$q], $this->right[$q], 999999]])->assertCreated();

        $stored = QuizAttempt::query()->sole();
        $this->assertSame([$this->right[$q]], $stored->answerMap()[$q]);
        $this->assertSame(1, $stored->attempt_no);
    }

    public function test_answers_are_rows_one_per_option_with_the_points_on_the_first(): void
    {
        $course = $this->makeCourse(CourseStatus::Published);
        $quiz = $this->addQuizLesson($course, [
            [QuizQuestionType::Multiple, 2, [['A', true], ['B', true], ['C', false]]],
            [QuizQuestionType::Single, 1, [['Yes', true], ['No', false]]],
        ]);
        $this->enroll($this->authUser, $course);
        [$multi, $single] = $quiz->questions()->with('options')->get()->all();
        $ids = $multi->options->pluck('id')->all();

        $this->postJson("/api/v1/lessons/{$quiz->id}/quiz-attempts", [
            // Two options for the first question, the second left unanswered.
            'answers' => [$multi->id => [$ids[1], $ids[0]]],
        ], $this->headers())->assertCreated()->assertJsonPath('data.points', [$multi->id => 2, $single->id => 0]);

        $rows = QuizAttemptAnswer::query()->orderBy('id')->get(['question_id', 'option_id', 'points'])
            ->map(fn ($r) => [$r->question_id, $r->option_id, $r->points])->all();
        $this->assertSame([
            [$multi->id, $ids[0], 2.0],      // points on the question's first row
            [$multi->id, $ids[1], null],
            [$single->id, null, 0.0],        // unanswered: one row, no option
        ], $rows);
    }

    public function test_the_most_missed_question_is_a_plain_query(): void
    {
        $q1 = array_key_first($this->right);
        $q2 = array_key_last($this->right);
        $this->attempt([$q1 => [$this->right[$q1]], $q2 => [$this->wrong[$q2]]]);   // q2 missed
        $this->attempt([$q1 => [$this->wrong[$q1]], $q2 => [$this->wrong[$q2]]]);   // both missed

        $missed = QuizAttemptAnswer::query()
            ->whereNotNull('points')->where('points', 0)
            ->selectRaw('question_id, COUNT(*) as missed')->groupBy('question_id')
            ->orderByDesc('missed')->pluck('missed', 'question_id')->all();

        $this->assertSame([$q2 => 2, $q1 => 1], array_map('intval', $missed));
    }

    public function test_a_locked_quiz_cannot_be_attempted(): void
    {
        $course = $this->makeCourse(CourseStatus::Published);
        $video = $this->addVideoLesson($course);
        $quiz = $this->addQuizLesson($course);
        $this->enroll($this->authUser, $course);

        $this->postJson("/api/v1/lessons/{$quiz->id}/quiz-attempts", ['answers' => []], $this->headers())
            ->assertStatus(409)->assertJsonPath('error.code', 'LESSON_LOCKED')->assertJsonPath('error.blocking_lesson_id', $video->id);
    }

    public function test_a_video_lesson_or_someone_elses_course_is_404(): void
    {
        $video = $this->addVideoLesson($this->course, required: false);
        $this->attempt([], $video)->assertNotFound();

        $this->enrollment->update(['status' => CourseEnrollmentStatus::Cancelled]);
        $this->attempt($this->allRight())->assertNotFound();
    }

    public function test_the_attempt_shape_is_validated(): void
    {
        $this->postJson("/api/v1/lessons/{$this->quiz->id}/quiz-attempts", [], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('answers');
        $this->attempt(['x' => ['not-an-id']])->assertUnprocessable();
    }
}
