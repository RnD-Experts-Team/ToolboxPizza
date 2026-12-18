<?php

namespace App\Models;

use App\Enums\CourseEnrollmentStatus;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One person in one course: the summary row every report reads.
 *
 * The summary columns (required_total, required_done, progress_percent,
 * quiz_score, status) have ONE writer: EnrollmentProgressService.
 */
class CourseEnrollment extends Model
{
    protected $fillable = [
        'course_id',
        'user_id',
        'assignment_id',
        'store_code',
        'due_date',
        'status',
        'required_total',
        'required_done',
        'progress_percent',
        'quiz_score',
        'started_at',
        'completed_at',
        'last_activity_at',
        'cancelled_at',
        'reminded_soon_at',
        'reminded_overdue_at',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => 'not_started',
        'required_total' => 0,
        'required_done' => 0,
        'progress_percent' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => CourseEnrollmentStatus::class,
            'due_date' => 'immutable_date',
            'required_total' => 'integer',
            'required_done' => 'integer',
            'progress_percent' => 'integer',
            'quiz_score' => 'float',
            'started_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'last_activity_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'reminded_soon_at' => 'immutable_datetime',
            'reminded_overdue_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Course, $this> */
    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<CourseAssignment, $this> */
    public function assignment(): BelongsTo
    {
        return $this->belongsTo(CourseAssignment::class, 'assignment_id');
    }

    /** @return HasMany<LessonProgress, $this> */
    public function lessonProgress(): HasMany
    {
        return $this->hasMany(LessonProgress::class, 'enrollment_id');
    }

    /** @return HasMany<QuizAttempt, $this> */
    public function quizAttempts(): HasMany
    {
        return $this->hasMany(QuizAttempt::class, 'enrollment_id')->orderBy('id');
    }

    /**
     * Open and past its due date. "Today" is UTC, like the rest of Toolbox.
     * A row due today is not overdue until tomorrow.
     */
    public function isOverdue(?DateTimeInterface $today = null): bool
    {
        $today = CarbonImmutable::parse($today ?? now('UTC'))->startOfDay();

        return $this->status->isOpen() && $this->due_date->lt($today);
    }

    /**
     * Everything but cancelled: what reports and "my courses" count.
     *
     * @param  Builder<CourseEnrollment>  $query
     * @return Builder<CourseEnrollment>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', '!=', CourseEnrollmentStatus::Cancelled->value);
    }

    /**
     * Not started or in progress.
     *
     * @param  Builder<CourseEnrollment>  $query
     * @return Builder<CourseEnrollment>
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', array_map(fn ($s) => $s->value, CourseEnrollmentStatus::open()));
    }

    /**
     * Open and past due - the same rule as isOverdue(), in SQL.
     *
     * @param  Builder<CourseEnrollment>  $query
     * @return Builder<CourseEnrollment>
     */
    public function scopeOverdue(Builder $query, ?DateTimeInterface $today = null): Builder
    {
        $today = CarbonImmutable::parse($today ?? now('UTC'))->toDateString();

        return $query->open()->where('due_date', '<', $today);
    }
}
