<?php

namespace App\Services\Courses;

use App\Enums\CourseEnrollmentSource;
use App\Enums\CourseEnrollmentStatus;
use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\CourseLesson;
use App\Models\LessonProgress;
use App\Models\QuizAttempt;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * HQ's course reports. Everything is read from `course_enrollments` - the
 * summary row kept current at write time - through its
 * (course_id, status, store_code) index. lesson_progress and quiz_attempts are
 * read only for ONE person's detail, never for a summary or a table.
 *
 * Cancelled enrollments are out of every number. "Today" is UTC.
 *
 * Every report is about ONE source - `assigned` (the default, what the report
 * always was) or `self` (started from the course library). The two never mix.
 * A self-started enrollment has no due date, so its overdue / on-time numbers
 * are null.
 */
class CourseReportQueryService
{
    /** Accepted `status` filters. `overdue` = open and past due (never stored). */
    public const STATUS_FILTERS = ['not_started', 'in_progress', 'completed', 'overdue'];

    /** `sort` key => column. Ties break on the enrollment id, so pages are stable. */
    public const SORTS = [
        'name' => 'users.name',
        'store' => 'course_enrollments.store_code',
        'status' => 'course_enrollments.status',
        'due_date' => 'course_enrollments.due_date',
        'progress' => 'course_enrollments.progress_percent',
        'quiz_score' => 'course_enrollments.quiz_score',
        'completed_at' => 'course_enrollments.completed_at',
        'last_activity_at' => 'course_enrollments.last_activity_at',
    ];

    /**
     * The numbers at the top of a course report. Only `store` changes them -
     * the status / search filters narrow the table, not the summary.
     *
     * One grouped query.
     *
     * @return array<string, int|float|null>
     */
    public function summary(Course $course, ?string $storeCode = null, CourseEnrollmentSource $source = CourseEnrollmentSource::Assigned): array
    {
        $dated = $source === CourseEnrollmentSource::Assigned;

        $today = now('UTC')->toDateString();

        $rows = DB::table('course_enrollments')
            ->select('status')
            ->selectRaw('COUNT(*) as total')
            ->selectRaw('SUM(CASE WHEN status IN (?, ?) AND due_date < ? THEN 1 ELSE 0 END) as overdue', ['not_started', 'in_progress', $today])
            ->selectRaw('SUM(CASE WHEN status = ? AND DATE(completed_at) <= due_date THEN 1 ELSE 0 END) as on_time', ['completed'])
            ->selectRaw('SUM(quiz_score) as quiz_sum')
            ->selectRaw('COUNT(quiz_score) as quiz_count')
            ->where('course_id', $course->id)
            ->where('status', '!=', CourseEnrollmentStatus::Cancelled->value)
            ->where('source', $source->value)
            ->when($storeCode, fn ($q, string $code) => $q->where('store_code', $code))
            ->groupBy('status')
            ->get();

        $by = $rows->keyBy('status');
        $count = fn (string $status) => (int) ($by[$status]->total ?? 0);

        $assigned = (int) $rows->sum('total');
        $completed = $count('completed');
        $onTime = (int) $rows->sum('on_time');
        $quizCount = (int) $rows->sum('quiz_count');

        return [
            'assigned' => $assigned,
            'not_started' => $count('not_started'),
            'in_progress' => $count('in_progress'),
            'completed' => $completed,
            'overdue' => $dated ? (int) $rows->sum('overdue') : null,
            'completion_percent' => $assigned > 0 ? round($completed * 100 / $assigned, 1) : 0.0,
            'completed_on_time' => $dated ? $onTime : null,
            // Of those who completed, how many did it by their due date.
            'on_time_percent' => $dated && $completed > 0 ? round($onTime * 100 / $completed, 1) : null,
            'average_quiz_score' => $quizCount > 0 ? round((float) $rows->sum('quiz_sum') / $quizCount, 2) : null,
        ];
    }

    /**
     * How many people each source has, for the two tabs. Only `store` changes it.
     *
     * @return array{assigned: int, self: int}
     */
    public function sourceCounts(Course $course, ?string $storeCode = null): array
    {
        $counts = DB::table('course_enrollments')
            ->where('course_id', $course->id)
            ->where('status', '!=', CourseEnrollmentStatus::Cancelled->value)
            ->when($storeCode, fn ($q, string $code) => $q->where('store_code', $code))
            ->groupBy('source')
            ->selectRaw('source, COUNT(*) as total')
            ->pluck('total', 'source');

        return [
            CourseEnrollmentSource::Assigned->value => (int) ($counts[CourseEnrollmentSource::Assigned->value] ?? 0),
            CourseEnrollmentSource::Self_->value => (int) ($counts[CourseEnrollmentSource::Self_->value] ?? 0),
        ];
    }

    /**
     * One page of the people table.
     *
     * @param  array<string, mixed>  $filters  validated CourseReportRequest data
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function people(Course $course, array $filters): LengthAwarePaginator
    {
        $perPage = min(max((int) ($filters['per_page'] ?? 50), 1), 200);

        return $this->peopleQuery($course, $filters)
            ->paginate($perPage)
            ->through(fn (CourseEnrollment $e) => $this->presentRow($e));
    }

    /**
     * The filtered, sorted people query - shared by the table and the export,
     * so the file is exactly what was on screen.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<CourseEnrollment>
     */
    public function peopleQuery(Course $course, array $filters): Builder
    {
        $today = now('UTC')->toDateString();
        $status = $filters['status'] ?? null;
        $search = trim((string) ($filters['search'] ?? ''));
        $sort = self::SORTS[$filters['sort'] ?? 'name'] ?? self::SORTS['name'];
        $direction = ($filters['direction'] ?? 'asc') === 'desc' ? 'desc' : 'asc';

        return CourseEnrollment::query()
            ->join('users', 'users.id', '=', 'course_enrollments.user_id')
            ->select('course_enrollments.*', 'users.name as user_name', 'users.email as user_email')
            // The person's cheat tally over every lesson, read through the
            // UNIQUE(enrollment_id, lesson_id) index - one row per lesson.
            ->selectSub(
                DB::table('lesson_progress')->selectRaw('COALESCE(SUM(skip_attempts), 0)')->whereColumn('lesson_progress.enrollment_id', 'course_enrollments.id'),
                'skip_attempts',
            )
            ->selectSub(
                DB::table('lesson_progress')->selectRaw('COALESCE(SUM(ignored_seconds), 0)')->whereColumn('lesson_progress.enrollment_id', 'course_enrollments.id'),
                'ignored_seconds',
            )
            ->where('course_enrollments.course_id', $course->id)
            ->where('course_enrollments.status', '!=', CourseEnrollmentStatus::Cancelled->value)
            ->where('course_enrollments.source', $filters['source'] ?? CourseEnrollmentSource::Assigned->value)
            ->when(($filters['store'] ?? null) ?: null, fn (Builder $q, string $code) => $q->where('course_enrollments.store_code', $code))
            ->when($status === 'overdue', fn (Builder $q) => $q
                ->whereIn('course_enrollments.status', ['not_started', 'in_progress'])
                ->where('course_enrollments.due_date', '<', $today))
            ->when($status !== null && $status !== 'overdue', fn (Builder $q) => $q->where('course_enrollments.status', $status))
            ->when($search !== '', function (Builder $q) use ($search) {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where(fn (Builder $w) => $w->where('users.name', 'like', $like)->orWhere('users.email', 'like', $like));
            })
            ->orderBy($sort, $direction)
            ->orderBy('course_enrollments.id');
    }

    /**
     * One row of the table / the export.
     *
     * @return array<string, mixed>
     */
    public function presentRow(CourseEnrollment $e): array
    {
        return [
            'enrollment_id' => $e->id,
            'source' => $e->source->value,
            'user' => ['id' => $e->user_id, 'name' => $e->user_name, 'email' => $e->user_email],
            'store_code' => $e->store_code,
            'status' => $e->status->value,
            'is_overdue' => $e->isOverdue(),
            'due_date' => $e->due_date?->toDateString(),
            'progress_percent' => $e->progress_percent,
            'required_done' => $e->required_done,
            'required_total' => $e->required_total,
            'quiz_score' => $e->quiz_score,
            'started_at' => $e->started_at?->toIso8601String(),
            'completed_at' => $e->completed_at?->toIso8601String(),
            // null until completed.
            'completed_on_time' => $e->completedOnTime(),
            'last_activity_at' => $e->last_activity_at?->toIso8601String(),
            // Over all of the person's lessons: reports with a jump or speed-up
            // refused, and the seconds refused. Null when not loaded (person detail).
            'skip_attempts' => isset($e->skip_attempts) ? (int) $e->skip_attempts : null,
            'ignored_seconds' => isset($e->ignored_seconds) ? (int) $e->ignored_seconds : null,
        ];
    }

    /**
     * One person in one course: every lesson with what they did in it, and
     * every quiz attempt. Includes removed lessons they had progress in, and a
     * cancelled enrollment (it is history). 404 when never assigned.
     *
     * @return array<string, mixed>
     */
    public function person(Course $course, int $userId): array
    {
        $enrollment = CourseEnrollment::query()
            ->where('course_id', $course->id)
            ->where('user_id', $userId)
            ->with('user')
            ->firstOrFail();

        $progress = LessonProgress::query()->where('enrollment_id', $enrollment->id)->get()->keyBy('lesson_id');
        $attempts = QuizAttempt::query()->where('enrollment_id', $enrollment->id)->with('answers')->orderBy('attempt_no')->get()->groupBy('lesson_id');

        $lessons = CourseLesson::withTrashed()
            ->where('course_id', $course->id)
            ->where(fn (Builder $q) => $q->whereNull('deleted_at')->orWhereIn('id', $progress->keys()))
            ->with('video')
            ->withCount('questions')
            ->orderByRaw('CASE WHEN deleted_at IS NULL THEN 0 ELSE 1 END')
            ->orderBy('position')->orderBy('id')
            ->get();

        $row = $this->presentRow($enrollment->setAttribute('user_name', $enrollment->user?->name)->setAttribute('user_email', $enrollment->user?->email));

        return [
            'course' => ['id' => $course->id, 'title' => $course->title, 'status' => $course->status->value, 'course_type' => $course->courseType?->present()],
            'enrollment' => $row + ['cancelled_at' => $enrollment->cancelled_at?->toIso8601String()],
            'lessons' => $lessons->map(function (CourseLesson $lesson) use ($progress, $attempts) {
                $p = $progress->get($lesson->id);

                $data = [
                    'id' => $lesson->id,
                    'type' => $lesson->type->value,
                    'title' => $lesson->title,
                    'position' => $lesson->position,
                    'is_required' => $lesson->is_required,
                    'removed' => $lesson->trashed(),
                    'completed_at' => $p?->completed_at?->toIso8601String(),
                ];

                if ($lesson->isVideo()) {
                    $data['video'] = [
                        'duration_seconds' => $lesson->video?->duration_seconds,
                        'percent' => $p?->percent ?? 0,
                        'watched_seconds' => $p?->watched_seconds ?? 0,
                        'max_position' => $p?->max_position ?? 0,
                        'last_watched_at' => $p?->last_progress_at?->toIso8601String(),
                        'skip_attempts' => $p?->skip_attempts ?? 0,
                        'ignored_seconds' => $p?->ignored_seconds ?? 0,
                    ];
                }

                if ($lesson->isQuiz()) {
                    $data['quiz'] = [
                        'pass_percent' => $lesson->pass_percent,
                        'max_attempts' => $lesson->max_attempts,
                        'extra_attempts' => $p?->extra_attempts ?? 0,
                        'attempts_used' => $p?->attempts_used ?? 0,
                        'best_score' => $p?->best_score,
                        'passed' => $p?->completed_at !== null,
                        'attempts' => ($attempts->get($lesson->id) ?? collect())->map(fn (QuizAttempt $a) => [
                            'attempt_no' => $a->attempt_no,
                            'score' => $a->score,
                            'passed' => $a->passed,
                            'answers' => $a->answerMap(),
                            'points' => $a->pointsMap(),
                            'submitted_at' => $a->submitted_at?->toIso8601String(),
                        ])->values()->all(),
                    ];
                }

                return $data;
            })->all(),
        ];
    }

    /**
     * Every course a person was ever assigned or started themselves,
     * cancelled included (marked); `source` tells which.
     *
     * @return array<string, mixed>
     */
    public function personCourses(int $userId): array
    {
        $user = User::query()->findOrFail($userId);

        $enrollments = CourseEnrollment::query()
            ->where('user_id', $userId)
            ->with(['course:id,title,status,course_type_id', 'course.courseType'])
            ->orderByDesc('id')
            ->get();

        return [
            'user' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email],
            'courses' => $enrollments->map(fn (CourseEnrollment $e) => [
                'course' => ['id' => $e->course->id, 'title' => $e->course->title, 'status' => $e->course->status->value, 'course_type' => $e->course->courseType?->present()],
                'enrollment_id' => $e->id,
                'source' => $e->source->value,
                'status' => $e->status->value,
                'is_overdue' => $e->isOverdue(),
                'store_code' => $e->store_code,
                'due_date' => $e->due_date?->toDateString(),
                'progress_percent' => $e->progress_percent,
                'quiz_score' => $e->quiz_score,
                'completed_at' => $e->completed_at?->toIso8601String(),
                'completed_on_time' => $e->completedOnTime(),
                'cancelled_at' => $e->cancelled_at?->toIso8601String(),
            ])->all(),
        ];
    }
}
