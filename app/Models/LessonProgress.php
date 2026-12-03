<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One person in one lesson. Video columns for a video lesson, quiz columns for
 * a quiz lesson. `completed_at` is set once and never cleared.
 */
class LessonProgress extends Model
{
    protected $table = 'lesson_progress';

    protected $fillable = [
        'enrollment_id',
        'lesson_id',
        'user_id',
        'watched_seconds',
        'max_position',
        'last_position',
        'percent',
        'last_progress_at',
        'skip_attempts',
        'ignored_seconds',
        'attempts_used',
        'extra_attempts',
        'best_score',
        'completed_at',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'watched_seconds' => 0,
        'max_position' => 0,
        'last_position' => 0,
        'percent' => 0,
        'skip_attempts' => 0,
        'ignored_seconds' => 0,
        'attempts_used' => 0,
        'extra_attempts' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'watched_seconds' => 'integer',
            'max_position' => 'integer',
            'last_position' => 'integer',
            'percent' => 'integer',
            'last_progress_at' => 'immutable_datetime',
            'skip_attempts' => 'integer',
            'ignored_seconds' => 'integer',
            'attempts_used' => 'integer',
            'extra_attempts' => 'integer',
            'best_score' => 'float',
            'completed_at' => 'immutable_datetime',
        ];
    }

    public function isCompleted(): bool
    {
        return $this->completed_at !== null;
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

    /** @return HasMany<QuizAttempt, $this> */
    public function attempts(): HasMany
    {
        return $this->hasMany(QuizAttempt::class, 'lesson_progress_id')->orderBy('attempt_no');
    }
}
