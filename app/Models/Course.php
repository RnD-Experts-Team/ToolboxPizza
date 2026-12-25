<?php

namespace App\Models;

use App\Enums\CourseStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A course: ordered video and quiz lessons, assigned with a due date.
 * Never deleted - archived.
 *
 * A public course (`is_public`) is also in the course library: anyone signed
 * in can start it, without a due date. `public_in_order` decides whether its
 * lessons unlock in order for those people (assigned people always go in order).
 */
class Course extends Model
{
    protected $fillable = [
        'title',
        'description',
        'course_type_id',
        'cover_path',
        'status',
        'is_public',
        'public_in_order',
        'created_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => CourseStatus::class,
            'is_public' => 'boolean',
            'public_in_order' => 'boolean',
        ];
    }

    /**
     * The live lessons in unlock order. Soft-deleted lessons are excluded by
     * the SoftDeletes scope on CourseLesson.
     *
     * @return HasMany<CourseLesson, $this>
     */
    public function lessons(): HasMany
    {
        return $this->hasMany(CourseLesson::class)->orderBy('position')->orderBy('id');
    }

    /** @return HasMany<CourseLesson, $this> */
    public function requiredLessons(): HasMany
    {
        return $this->lessons()->where('is_required', true);
    }

    /** @return HasMany<CourseEnrollment, $this> */
    public function enrollments(): HasMany
    {
        return $this->hasMany(CourseEnrollment::class);
    }

    /** @return HasMany<CourseAssignment, $this> */
    public function assignments(): HasMany
    {
        return $this->hasMany(CourseAssignment::class)->orderByDesc('id');
    }

    /**
     * The course's type, even when that type was deleted later (it keeps its name).
     *
     * @return BelongsTo<CourseType, $this>
     */
    public function courseType(): BelongsTo
    {
        return $this->belongsTo(CourseType::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * The course library: public and published.
     *
     * @param  Builder<Course>  $query
     * @return Builder<Course>
     */
    public function scopeInLibrary(Builder $query): Builder
    {
        return $query->where('is_public', true)->where('status', CourseStatus::Published->value);
    }

    /**
     * @param  Builder<Course>  $query
     * @return Builder<Course>
     */
    public function scopeWithStatus(Builder $query, CourseStatus $status): Builder
    {
        return $query->where('status', $status->value);
    }
}
