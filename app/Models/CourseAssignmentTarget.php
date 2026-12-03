<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One pick of an assignment: a user id, a store code or a role name.
 * Written with the assignment, never updated.
 */
class CourseAssignmentTarget extends Model
{
    public const USER = 'user';

    public const STORE = 'store';

    public const ROLE = 'role';

    public $timestamps = false;

    protected $fillable = [
        'assignment_id',
        'kind',
        'value',
    ];

    /** @return BelongsTo<CourseAssignment, $this> */
    public function assignment(): BelongsTo
    {
        return $this->belongsTo(CourseAssignment::class, 'assignment_id');
    }
}
