<?php

namespace App\Services\Courses;

use App\Enums\QuizQuestionType;
use App\Exceptions\CourseException;
use App\Models\CourseEnrollment;
use App\Models\CourseLesson;
use App\Models\LessonProgress;
use App\Models\QuizAttempt;
use App\Models\QuizQuestion;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Quiz attempts: scoring, the attempt limit, and when the right answers may
 * be shown.
 *
 * Scoring (per question, out of its points):
 *   single:   all or nothing - exactly the one right option picked;
 *   multiple: points × max(0, (right picked − wrong picked) / right options).
 *             A wrong pick cancels a right one, and it never goes below 0.
 * Duplicate option ids, and ids that belong to another question, are ignored.
 *
 * Attempts: max_attempts (+ any extra HQ granted). The SERVER numbers them -
 * the client sends only the answers. A double click, or a retry after a
 * timeout, does not use up an attempt: the person's rows are locked, and the
 * SAME answers arriving again within `quiz_resend_window_seconds` (10) of the
 * last attempt get that attempt's stored result back.
 *
 * The right answers are revealed only once the quiz is passed or the last
 * attempt is used - never while attempts remain.
 */
class QuizService
{
    public function __construct(
        private readonly LessonAccess $access,
        private readonly EnrollmentProgressService $enrollments,
    ) {}

    /**
     * @param  array<int|string, mixed>  $answers  question id => [option id, ...]
     * @return array<string, mixed>
     */
    public function submit(User $user, int $lessonId, array $answers): array
    {
        return DB::transaction(function () use ($user, $lessonId, $answers) {
            [$enrollment, $lesson] = $this->access->forLearner($user, $lessonId, lock: true);

            if (! $lesson->isQuiz()) {
                throw (new ModelNotFoundException)->setModel(CourseLesson::class);
            }

            $progress = LessonProgress::query()->firstOrCreate(
                ['enrollment_id' => $enrollment->id, 'lesson_id' => $lesson->id],
                ['user_id' => $user->id],
            );

            $lesson->load('questions.options');
            [$points, $clean, $score] = $this->score($lesson, $answers);

            // The same answers again, moments after the last attempt: a double
            // click or a retry - answer with that attempt, count nothing.
            $resent = $this->recentSameAttempt($progress, $clean);
            if ($resent !== null) {
                return $this->reply($enrollment, $lesson, $progress, $resent, resent: true);
            }

            if (! $this->access->isFreeMode($enrollment)) {
                $this->access->assertOpen($enrollment, $lesson);
            }
            if ($progress->completed_at !== null) {
                throw CourseException::quizAlreadyPassed();
            }

            $allowed = $this->allowedAttempts($lesson, $progress);
            if ($progress->attempts_used >= $allowed) {
                throw CourseException::quizNoAttemptsLeft($allowed);
            }

            $passed = $score >= (int) $lesson->pass_percent;

            $attempt = QuizAttempt::query()->create([
                'lesson_progress_id' => $progress->id,
                'enrollment_id' => $enrollment->id,
                'lesson_id' => $lesson->id,
                'user_id' => $user->id,
                'attempt_no' => $progress->attempts_used + 1,
                'score' => $score,
                'passed' => $passed,
                'submitted_at' => now(),
            ]);

            // What was picked, as rows (quiz_attempt_answers) - no JSON.
            $attempt->recordAnswers($clean, $points);

            $progress->attempts_used++;
            $progress->best_score = max((float) ($progress->best_score ?? 0), $score);
            if ($passed) {
                $progress->completed_at = now();
            }
            $progress->save();

            $this->enrollments->recalculate($enrollment, activity: true);

            return $this->reply($enrollment, $lesson, $progress, $attempt, resent: false);
        });
    }

    /**
     * The person's last attempt at this quiz, if it was submitted within the
     * resend window with exactly these (cleaned) answers.
     *
     * @param  array<int, array<int, int>>  $clean
     */
    private function recentSameAttempt(LessonProgress $progress, array $clean): ?QuizAttempt
    {
        $last = QuizAttempt::query()
            ->where('lesson_progress_id', $progress->id)
            ->with('answers')
            ->orderByDesc('attempt_no')
            ->first();

        $window = (int) config('toolbox.courses.quiz_resend_window_seconds');
        if ($last === null || $last->submitted_at->lt(now()->subSeconds($window))) {
            return null;
        }

        $previous = $last->answerMap();
        ksort($previous);
        ksort($clean);

        return $previous == $clean ? $last : null;
    }

    /**
     * @param  array<int|string, mixed>  $answers
     * @return array{0: array<int, float>, 1: array<int, array<int, int>>, 2: float} [points per question, cleaned answers, score %]
     */
    public function score(CourseLesson $lesson, array $answers): array
    {
        $points = [];
        $clean = [];
        $earned = 0.0;
        $total = 0;

        foreach ($lesson->questions as $question) {
            $picked = $this->picked($question, $answers[$question->id] ?? $answers[(string) $question->id] ?? []);
            $clean[$question->id] = $picked;
            $points[$question->id] = $this->scoreQuestion($question, $picked);
            $earned += $points[$question->id];
            $total += $question->points;
        }

        $score = $total > 0 ? round($earned / $total * 100, 2) : 0.0;

        return [$points, $clean, $score];
    }

    /**
     * @param  array<int, int>  $picked  already cleaned: unique ids of this question's options
     */
    public function scoreQuestion(QuizQuestion $question, array $picked): float
    {
        $correct = $question->options->where('is_correct', true)->pluck('id')->map(fn ($id) => (int) $id)->all();

        if ($question->type === QuizQuestionType::Single) {
            return (count($picked) === 1 && in_array($picked[0], $correct, true)) ? (float) $question->points : 0.0;
        }

        if ($correct === []) {
            return 0.0;
        }

        $good = count(array_intersect($picked, $correct));
        $bad = count($picked) - $good;

        return round($question->points * max(0, ($good - $bad) / count($correct)), 2);
    }

    public function allowedAttempts(CourseLesson $lesson, LessonProgress $progress): int
    {
        return (int) $lesson->max_attempts + (int) $progress->extra_attempts;
    }

    /** Passed, or nothing left to try: the right answers may be shown. */
    public function mayReveal(CourseLesson $lesson, LessonProgress $progress): bool
    {
        return $progress->completed_at !== null || $progress->attempts_used >= $this->allowedAttempts($lesson, $progress);
    }

    /**
     * Unique option ids that belong to this question, sorted.
     *
     * @return array<int, int>
     */
    private function picked(QuizQuestion $question, mixed $raw): array
    {
        $own = $question->options->pluck('id')->map(fn ($id) => (int) $id)->all();
        $ids = array_map('intval', array_filter((array) $raw, fn ($v) => is_numeric($v)));
        $ids = array_values(array_unique(array_intersect($ids, $own)));
        sort($ids);

        return $ids;
    }

    /**
     * @return array<string, mixed>
     */
    private function reply(CourseEnrollment $enrollment, CourseLesson $lesson, LessonProgress $progress, QuizAttempt $attempt, bool $resent): array
    {
        $lesson->loadMissing('questions.options');
        $allowed = $this->allowedAttempts($lesson, $progress);
        $reveal = $this->mayReveal($lesson, $progress);

        return [
            'lesson_id' => $lesson->id,
            'attempt_no' => $attempt->attempt_no,
            'score' => $attempt->score,
            'passed' => $attempt->passed,
            'pass_percent' => $lesson->pass_percent,
            'points' => $attempt->loadMissing('answers')->pointsMap(),
            'resent' => $resent,
            'attempts_used' => $progress->attempts_used,
            'attempts_left' => max(0, $allowed - $progress->attempts_used),
            'best_score' => $progress->best_score,
            'completed' => $progress->completed_at !== null,
            // Only once passed or out of attempts: question id => right option ids.
            'correct_options' => $reveal
                ? $lesson->questions->mapWithKeys(fn (QuizQuestion $q) => [
                    $q->id => $q->options->where('is_correct', true)->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
                ])->all()
                : null,
            'next_lesson_id' => $this->access->nextLessonId($lesson),
            'course' => [
                'status' => $enrollment->status->value,
                'progress_percent' => $enrollment->progress_percent,
                'required_done' => $enrollment->required_done,
                'required_total' => $enrollment->required_total,
            ],
        ];
    }
}
