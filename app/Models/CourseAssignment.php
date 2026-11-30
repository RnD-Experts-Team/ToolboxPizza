<?php

namespace App\Models;

use App\Enums\CourseAudience;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One "Assign" click as the admin made it. Written once, never updated.
 */
class CourseAssignment extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'course_id',
        'audience',
        'user_ids',
        'stores',
        'roles',
        'due_date',
        'created_count',
        'skipped_count',
        'reactivated_count',
        'assigned_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'audience' => CourseAudience::class,
            'user_ids' => 'array',
            'stores' => 'array',
            'roles' => 'array',
            'due_date' => 'immutable_date',
            'created_count' => 'integer',
            'skipped_count' => 'integer',
            'reactivated_count' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Course, $this> */
    public function course(): BelongsTo
    {
        return $this->belongsTo(Course::class);
    }

    /** @return BelongsTo<User, $this> */
    public function assigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    /** @return HasMany<CourseEnrollment, $this> */
    public function enrollments(): HasMany
    {
        return $this->hasMany(CourseEnrollment::class, 'assignment_id');
    }
}
