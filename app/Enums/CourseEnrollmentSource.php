<?php

namespace App\Enums;

/**
 * How a person came to be in a course.
 *
 *  assigned  an admin assigned it, with a due date
 *  self      they started a public course from the library: no assignment,
 *            no due date, never overdue, never reminded
 *
 * A self-started enrollment that is assigned later becomes `assigned` and
 * keeps its progress. Reports show one source at a time.
 */
enum CourseEnrollmentSource: string
{
    case Assigned = 'assigned';
    case Self_ = 'self';
}
