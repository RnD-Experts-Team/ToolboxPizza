<?php

namespace Tests\Unit\Courses;

use App\Enums\QuizQuestionType;
use App\Models\CourseLesson;
use App\Models\QuizOption;
use App\Models\QuizQuestion;
use App\Services\Courses\QuizService;
use Tests\TestCase;

/**
 * Scoring rules, on in-memory models - no database.
 *
 *   single:   all or nothing
 *   multiple: points × max(0, (right picked − wrong picked) / right options)
 */
class QuizScoringTest extends TestCase
{
    private QuizService $quiz;

    protected function setUp(): void
    {
        parent::setUp();

        $this->quiz = app(QuizService::class);
    }

    /**
     * @param  array<int, bool>  $options  option id => is_correct
     */
    private function question(int $id, QuizQuestionType $type, int $points, array $options): QuizQuestion
    {
        $q = (new QuizQuestion)->forceFill(['id' => $id, 'type' => $type, 'points' => $points]);
        $q->setRelation('options', collect($options)->map(
            fn (bool $correct, int $optionId) => (new QuizOption)->forceFill(['id' => $optionId, 'is_correct' => $correct]),
        )->values());

        return $q;
    }

    public function test_single_choice_is_all_or_nothing(): void
    {
        $q = $this->question(1, QuizQuestionType::Single, 2, [10 => true, 11 => false]);

        $this->assertSame(2.0, $this->quiz->scoreQuestion($q, [10]));
        $this->assertSame(0.0, $this->quiz->scoreQuestion($q, [11]));
        $this->assertSame(0.0, $this->quiz->scoreQuestion($q, [10, 11]), 'both picked is not an answer');
        $this->assertSame(0.0, $this->quiz->scoreQuestion($q, []));
    }

    public function test_multiple_choice_gives_partial_credit_and_wrong_picks_cancel_right_ones(): void
    {
        // 3 right (20, 21, 22), 1 wrong (23), worth 3 points.
        $q = $this->question(2, QuizQuestionType::Multiple, 3, [20 => true, 21 => true, 22 => true, 23 => false]);

        $this->assertSame(3.0, $this->quiz->scoreQuestion($q, [20, 21, 22]));
        $this->assertSame(2.0, $this->quiz->scoreQuestion($q, [20, 21]));
        $this->assertSame(1.0, $this->quiz->scoreQuestion($q, [20, 21, 23]), '(2 − 1) / 3 × 3');
        $this->assertSame(0.0, $this->quiz->scoreQuestion($q, [20, 23]), '(1 − 1) / 3');
        $this->assertSame(0.0, $this->quiz->scoreQuestion($q, [23]), 'never below zero');
        $this->assertSame(0.67, $this->quiz->scoreQuestion($this->question(3, QuizQuestionType::Multiple, 2, [30 => true, 31 => true, 32 => true]), [30]));
    }

    public function test_a_whole_attempt_scores_as_a_percentage_ignoring_junk(): void
    {
        $lesson = new CourseLesson;
        $lesson->setRelation('questions', collect([
            $this->question(1, QuizQuestionType::Single, 2, [10 => true, 11 => false]),
            $this->question(2, QuizQuestionType::Multiple, 2, [20 => true, 21 => true, 22 => false]),
        ]));

        [$points, $clean, $score] = $this->quiz->score($lesson, [
            1 => [10, 10, 999],            // a duplicate and a made-up id
            2 => [20, 10],                 // an option of ANOTHER question
            77 => [1],                     // a question that does not exist
        ]);

        $this->assertSame([1 => 2.0, 2 => 1.0], $points);
        $this->assertSame([1 => [10], 2 => [20]], $clean);
        $this->assertSame(75.0, $score);
    }

    public function test_unanswered_questions_score_zero(): void
    {
        $lesson = new CourseLesson;
        $lesson->setRelation('questions', collect([
            $this->question(1, QuizQuestionType::Single, 1, [10 => true, 11 => false]),
            $this->question(2, QuizQuestionType::Single, 3, [20 => true, 21 => false]),
        ]));

        [, , $score] = $this->quiz->score($lesson, [1 => [10]]);

        $this->assertSame(25.0, $score);
    }
}
