<?php

namespace App\Services\Courses;

use App\Enums\CourseEnrollmentSource;
use App\Enums\CourseEnrollmentStatus;
use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\CourseLesson;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * The course library: public, published courses anyone signed in can start.
 *
 * Starting one creates an ordinary enrollment with source `self` - no
 * assignment, no due date - so the player, progress, quizzes and reports all
 * work exactly as for an assigned course. Starting twice is the same
 * enrollment. A course already assigned to them opens as it is.
 */
class CourseLibraryService
{
    public function __construct(
        private readonly CourseLearningQueryService $learning,
        private readonly CourseAudienceResolver $audience,
        private readonly EnrollmentProgressService $progress,
    ) {}

    /**
     * @param  array{search?: ?string, course_type_id?: ?int, per_page?: int}  $filters
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function index(User $user, array $filters = []): LengthAwarePaginator
    {
        $perPage = min(max((int) ($filters['per_page'] ?? 20), 1), 100);

        $page = Course::query()
            ->inLibrary()
            ->with('courseType')
            ->withCount('lessons')
            ->when($filters['course_type_id'] ?? null, fn (Builder $q, $t) => $q->where('course_type_id', (int) $t))
            ->when($filters['search'] ?? null, fn (Builder $q, string $s) => $q->where('title', 'like', '%'.addcslashes($s, '%_\\').'%'))
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        $mine = CourseEnrollment::query()
            ->where('user_id', $user->id)
            ->whereIn('course_id', $page->getCollection()->pluck('id'))
            ->active()
            ->get()
            ->keyBy('course_id');

        return $page->through(fn (Course $c) => [
            'course' => $this->learning->presentCourse($c),
            // null = not started: show "Start". Otherwise "Continue" (open it).
            'enrollment' => ($e = $mine->get($c->id)) ? $this->learning->presentEnrollment($e) : null,
        ]);
    }

    /**
     * Start a library course: their enrollment, created if needed.
     *
     *  - none yet            → created, source self, no due date
     *  - active (any source) → returned as it is
     *  - cancelled           → back, as self, with its progress
     *
     * A course not in the library is a 404, like any course they may not see.
     *
     * @return array{created: bool, enrollment: CourseEnrollment}
     */
    public function start(User $user, int $courseId): array
    {
        return DB::transaction(function () use ($user, $courseId) {
            // Locked like an assignment, so a double click and an admin
            // assigning at the same moment cannot race into the unique key.
            $course = Course::query()->inLibrary()->lockForUpdate()->find($courseId);
            if ($course === null) {
                throw (new ModelNotFoundException)->setModel(Course::class);
            }

            $enrollment = CourseEnrollment::query()
                ->where('course_id', $course->id)
                ->where('user_id', $user->id)
                ->lockForUpdate()
                ->first();

            if ($enrollment !== null && $enrollment->status !== CourseEnrollmentStatus::Cancelled) {
                return ['created' => false, 'enrollment' => $enrollment];
            }

            if ($enrollment !== null) {
                $enrollment->fill([
                    'source' => CourseEnrollmentSource::Self_,
                    'due_date' => null,
                    'status' => $enrollment->started_at ? CourseEnrollmentStatus::InProgress : CourseEnrollmentStatus::NotStarted,
                    'cancelled_at' => null,
                    'reminded_soon_at' => null,
                    'reminded_overdue_at' => null,
                ]);
                $this->progress->recalculate($enrollment, activity: false);

                return ['created' => false, 'enrollment' => $enrollment];
            }

            $enrollment = CourseEnrollment::query()->create([
                'course_id' => $course->id,
                'user_id' => $user->id,
                'assignment_id' => null,
                'source' => CourseEnrollmentSource::Self_,
                'store_code' => $this->audience->storeOf((int) $user->id),
                'due_date' => null,
                'status' => CourseEnrollmentStatus::NotStarted,
                'required_total' => CourseLesson::query()->where('course_id', $course->id)->where('is_required', true)->count(),
            ]);

            return ['created' => true, 'enrollment' => $enrollment];
        });
    }
}
