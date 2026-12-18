<?php

namespace App\Models;

use App\Enums\CourseAudience;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One "Assign" click as the admin made it. Written once, never updated.
 * What was picked is in `targets` (course_assignment_targets), one row per pick.
 */
class CourseAssignment extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'course_id',
        'audience',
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

    /** @return HasMany<CourseAssignmentTarget, $this> */
    public function targets(): HasMany
    {
        return $this->hasMany(CourseAssignmentTarget::class, 'assignment_id')->orderBy('id');
    }

    /**
     * The picks of one kind, in the order they were made. Null when that kind
     * was not part of the choice (so the history can tell "none" from "empty").
     *
     * @return array<int, string|int>|null
     */
    public function picked(string $kind): ?array
    {
        $values = $this->targets->where('kind', $kind)->pluck('value')
            ->map(fn ($v) => $kind === CourseAssignmentTarget::USER ? (int) $v : (string) $v)
            ->values()->all();

        return $values === [] ? null : $values;
    }

    /**
     * Writes the picks of one assignment, in batches.
     *
     * @param  array<int, int>  $userIds
     * @param  array<int, string>  $stores
     * @param  array<int, string>  $roles
     */
    public function recordTargets(array $userIds, array $stores, array $roles): void
    {
        $rows = [];
        foreach ($userIds as $id) {
            $rows[] = ['assignment_id' => $this->id, 'kind' => CourseAssignmentTarget::USER, 'value' => (string) (int) $id];
        }
        foreach ($stores as $code) {
            $rows[] = ['assignment_id' => $this->id, 'kind' => CourseAssignmentTarget::STORE, 'value' => (string) $code];
        }
        foreach ($roles as $role) {
            $rows[] = ['assignment_id' => $this->id, 'kind' => CourseAssignmentTarget::ROLE, 'value' => (string) $role];
        }

        foreach (array_chunk($rows, 1000) as $chunk) {
            CourseAssignmentTarget::query()->insert($chunk);
        }
    }
}
