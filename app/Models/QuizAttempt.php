<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One submitted quiz attempt. Written once, never updated.
 * What was picked, and the points per question, are rows in `answers`
 * (quiz_attempt_answers).
 */
class QuizAttempt extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'lesson_progress_id',
        'enrollment_id',
        'lesson_id',
        'user_id',
        'attempt_no',
        'score',
        'passed',
        'submitted_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'attempt_no' => 'integer',
            'score' => 'float',
            'passed' => 'boolean',
            'submitted_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<LessonProgress, $this> */
    public function lessonProgress(): BelongsTo
    {
        return $this->belongsTo(LessonProgress::class, 'lesson_progress_id');
    }

    /** @return BelongsTo<CourseEnrollment, $this> */
    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(CourseEnrollment::class, 'enrollment_id');
    }

    /** @return BelongsTo<CourseLesson, $this> */
    public function lesson(): BelongsTo
    {
        return $this->belongsTo(CourseLesson::class, 'lesson_id')->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<QuizAttemptAnswer, $this> */
    public function answers(): HasMany
    {
        return $this->hasMany(QuizAttemptAnswer::class, 'attempt_id')->orderBy('id');
    }

    /**
     * Writes what was picked: one row per option, one row with no option for
     * a question left unanswered, the question's points on its first row.
     *
     * @param  array<int, array<int, int>>  $picked  question id => sorted option ids
     * @param  array<int, float>  $points  question id => points earned
     */
    public function recordAnswers(array $picked, array $points): void
    {
        $rows = [];
        foreach ($picked as $questionId => $optionIds) {
            $first = true;
            foreach ($optionIds === [] ? [null] : $optionIds as $optionId) {
                $rows[] = [
                    'attempt_id' => $this->id,
                    'question_id' => (int) $questionId,
                    'option_id' => $optionId,
                    'points' => $first ? (float) ($points[$questionId] ?? 0) : null,
                ];
                $first = false;
            }
        }

        if ($rows !== []) {
            QuizAttemptAnswer::query()->insert($rows);
        }
    }

    /**
     * question id => [option ids picked] - the shape the API has always returned.
     *
     * @return array<int, array<int, int>>
     */
    public function answerMap(): array
    {
        $map = [];
        foreach ($this->answers as $row) {
            $map[$row->question_id] ??= [];
            if ($row->option_id !== null) {
                $map[$row->question_id][] = $row->option_id;
            }
        }

        return $map;
    }

    /**
     * question id => points earned.
     *
     * @return array<int, float>
     */
    public function pointsMap(): array
    {
        $map = [];
        foreach ($this->answers as $row) {
            if ($row->points !== null) {
                $map[$row->question_id] = $row->points;
            }
        }

        return $map;
    }
}
