<?php

namespace App\Models;

use App\Enums\CourseLessonType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A video or quiz in a course. Soft-deleted so existing progress and attempts
 * still point at something.
 */
class CourseLesson extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'course_id',
        'type',
        'title',
        'position',
        'is_required',
        'video_id',
        'pass_percent',
        'max_attempts',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => CourseLessonType::class,
            'position' => 'integer',
            'is_required' => 'boolean',
            'pass_percent' => 'integer',
            'max_attempts' => 'integer',
        ];
    }

    public function isVideo(): bool
    {
        return $this->type === CourseLessonType::Video;
    }

    public function isQuiz(): bool
    {
        return $this->type === CourseLessonType::Quiz;
    }

    /** @return BelongsTo<Course, $this> */
    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    /** @return BelongsTo<CourseVideo, $this> */
    public function video(): BelongsTo
    {
        return $this->belongsTo(CourseVideo::class, 'video_id');
    }

    /** @return HasMany<QuizQuestion, $this> */
    public function questions(): HasMany
    {
        return $this->hasMany(QuizQuestion::class, 'lesson_id')->orderBy('position')->orderBy('id');
    }

    /** @return HasMany<LessonProgress, $this> */
    public function progress(): HasMany
    {
        return $this->hasMany(LessonProgress::class, 'lesson_id');
    }

    /** @return HasMany<QuizAttempt, $this> */
    public function attempts(): HasMany
    {
        return $this->hasMany(QuizAttempt::class, 'lesson_id');
    }
}
