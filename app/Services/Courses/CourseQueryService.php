<?php

namespace App\Services\Courses;

use App\Enums\CourseEnrollmentSource;
use App\Enums\CourseEnrollmentStatus;
use App\Enums\CourseStatus;
use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\CourseAssignmentTarget;
use App\Models\CourseEnrollment;
use App\Models\CourseLesson;
use App\Models\CourseVideo;
use App\Models\QuizOption;
use App\Models\QuizQuestion;
use App\Models\User;
use App\Services\Courses\Transcoding\CourseVideoTranscodeService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * The admin's reads: the course list (also the reports overview) and the
 * builder screen. Everything is shaped by present*() here, nowhere else.
 *
 * Counts come from course_enrollments only - one grouped query for a whole
 * page of courses, through the (course_id, status, store_code) index. Overdue
 * is computed in that query, never stored.
 */
class CourseQueryService
{
    public function __construct(
        private readonly CourseVideoUploadService $uploads,
        private readonly CourseVideoTranscodeService $transcoding,
    ) {}

    /**
     * @param  array{status?: ?string, search?: ?string, store?: ?string, course_type_id?: ?int, per_page?: int}  $filters
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function index(array $filters = []): LengthAwarePaginator
    {
        $perPage = min(max((int) ($filters['per_page'] ?? 20), 1), 100);
        $store = ($filters['store'] ?? null) ?: null;

        $page = Course::query()
            ->with(['creator', 'courseType'])
            ->withCount('lessons')
            ->when($filters['status'] ?? null, fn (Builder $q, string $s) => $q->where('status', $s))
            ->when($filters['course_type_id'] ?? null, fn (Builder $q, $t) => $q->where('course_type_id', (int) $t))
            ->when(isset($filters['public']), fn (Builder $q) => $q->where('is_public', (bool) $filters['public']))
            ->when($filters['search'] ?? null, fn (Builder $q, string $s) => $q->where('title', 'like', '%'.addcslashes($s, '%_\\').'%'))
            // A store narrows the list to courses someone there is assigned to.
            ->when($store, fn (Builder $q, string $code) => $q->whereHas(
                'enrollments',
                fn (Builder $e) => $e->where('store_code', $code)->active(),
            ))
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        $counts = $this->counts($page->getCollection()->pluck('id')->all(), $store);

        return $page->through(fn (Course $c) => $this->present($c) + ['counts' => $counts[$c->id] ?? self::emptyCounts()]);
    }

    /**
     * The builder screen in one read: the course, every live lesson with its
     * video (and a signed preview link) or its questions WITH the correct
     * answers, the assignment history, and the upload settings the browser
     * must use.
     *
     * @return array<string, mixed>
     */
    public function show(Course $course, User $viewer): array
    {
        $course->load([
            'creator',
            'courseType',
            'lessons' => fn ($q) => $q
                ->with(['video.qualities', 'questions.options'])
                ->withExists(['progress as has_progress', 'attempts as has_attempts']),
            'assignments' => fn ($q) => $q->with(['assigner', 'targets'])->limit(50),
        ]);

        return $this->present($course) + [
            'counts' => $this->counts([$course->id])[$course->id] ?? self::emptyCounts(),
            'lessons' => $course->lessons->map(fn (CourseLesson $l) => $this->presentLesson($l, $viewer))->all(),
            'assignments' => $course->assignments->map(fn (CourseAssignment $a) => $this->presentAssignment($a))->all(),
            'upload' => [
                // The chunk size this server accepts (lowered to its PHP limits).
                'chunk_size_bytes' => $this->uploads->chunkSizeBytes(),
                // After an nginx 413, halve the chunk size - never below this.
                'min_chunk_bytes' => CourseVideoUploadService::MIN_CHUNK_BYTES,
                'max_chunks' => CourseVideoUploadService::MAX_CHUNKS,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function present(Course $course): array
    {
        return [
            'id' => $course->id,
            'title' => $course->title,
            'description' => $course->description,
            'course_type' => $course->courseType?->present(),
            'cover_url' => $course->cover_path
                ? Storage::disk((string) config('toolbox.courses.cover_disk'))->url($course->cover_path)
                : null,
            'status' => $course->status->value,
            'status_label' => $course->status->label(),
            'is_public' => $course->is_public,
            'public_in_order' => $course->public_in_order,
            // What the status buttons can offer; anything else is COURSE_STATUS_TRANSITION.
            'allowed_transitions' => array_map(fn (CourseStatus $s) => $s->value, $course->status->allowedTransitions()),
            'is_editable' => $course->status->isEditable(),
            'lessons_count' => $course->lessons_count ?? $course->lessons()->count(),
            'created_by' => $course->relationLoaded('creator') && $course->creator
                ? ['id' => $course->creator->id, 'name' => $course->creator->name]
                : ['id' => $course->created_by],
            'created_at' => $course->created_at?->toIso8601String(),
            'updated_at' => $course->updated_at?->toIso8601String(),
        ];
    }

    /**
     * The admin's view of a lesson. `has_progress` / `has_attempts` tell the
     * UI up front that a video can no longer be replaced (LESSON_HAS_PROGRESS)
     * or questions changed (QUIZ_LOCKED).
     *
     * @return array<string, mixed>
     */
    public function presentLesson(CourseLesson $lesson, User $viewer): array
    {
        $data = [
            'id' => $lesson->id,
            'type' => $lesson->type->value,
            'title' => $lesson->title,
            'position' => $lesson->position,
            'is_required' => $lesson->is_required,
            'video' => null,
            'quiz' => null,
        ];

        if ($lesson->isVideo()) {
            $data['has_progress'] = (bool) ($lesson->has_progress ?? $lesson->progress()->exists());
            $data['video'] = $lesson->video ? $this->presentVideo($lesson->video, $viewer) : null;
        }

        if ($lesson->isQuiz()) {
            $data['has_attempts'] = (bool) ($lesson->has_attempts ?? $lesson->attempts()->exists());
            $data['quiz'] = [
                'pass_percent' => $lesson->pass_percent,
                'max_attempts' => $lesson->max_attempts,
                'total_points' => (int) $lesson->questions->sum('points'),
                'questions' => $lesson->questions->map(fn (QuizQuestion $q) => [
                    'id' => $q->id,
                    'type' => $q->type->value,
                    'text' => $q->text,
                    'points' => $q->points,
                    'position' => $q->position,
                    'options' => $q->options->map(fn (QuizOption $o) => [
                        'id' => $o->id,
                        'text' => $o->text,
                        'is_correct' => $o->is_correct,
                        'position' => $o->position,
                    ])->all(),
                ])->all(),
            ];
        }

        return $data;
    }

    /** @return array<string, mixed> */
    private function presentVideo(CourseVideo $video, User $viewer): array
    {
        $transcoding = $this->transcoding->presentForAdmin($video, $viewer->id);

        return [
            'id' => $video->id,
            'file_name' => $video->file_name,
            'size_bytes' => $video->size_bytes,
            'duration_seconds' => $video->duration_seconds,
            'width' => $video->width,
            'height' => $video->height,
            // The admin previews it like a learner would - without the seek
            // block. `stream_url` is the high level, as for the learner.
            'stream_url' => end($transcoding['qualities'])['stream_url'],
        ] + $transcoding;
    }

    /**
     * @return array<string, mixed>
     */
    public function presentAssignment(CourseAssignment $assignment): array
    {
        return [
            'id' => $assignment->id,
            'audience' => $assignment->audience->value,
            // Same shape as before the picks moved to their own table.
            'user_ids' => $assignment->picked(CourseAssignmentTarget::USER),
            'stores' => $assignment->picked(CourseAssignmentTarget::STORE),
            'roles' => $assignment->picked(CourseAssignmentTarget::ROLE),
            'due_date' => $assignment->due_date?->toDateString(),
            'created_count' => $assignment->created_count,
            'skipped_count' => $assignment->skipped_count,
            'reactivated_count' => $assignment->reactivated_count,
            'assigned_by' => $assignment->relationLoaded('assigner') && $assignment->assigner
                ? ['id' => $assignment->assigner->id, 'name' => $assignment->assigner->name]
                : ['id' => $assignment->assigned_by],
            'created_at' => $assignment->created_at?->toIso8601String(),
        ];
    }

    /**
     * One person's enrollment as HQ sees it after an edit.
     *
     * @return array<string, mixed>
     */
    public function presentEnrollment(CourseEnrollment $enrollment): array
    {
        $enrollment->loadMissing('user');

        return [
            'id' => $enrollment->id,
            'course_id' => $enrollment->course_id,
            'user' => $enrollment->user
                ? ['id' => $enrollment->user->id, 'name' => $enrollment->user->name]
                : ['id' => $enrollment->user_id],
            'store_code' => $enrollment->store_code,
            'source' => $enrollment->source->value,
            'status' => $enrollment->status->value,
            'is_overdue' => $enrollment->isOverdue(),
            'due_date' => $enrollment->due_date?->toDateString(),
            'required_total' => $enrollment->required_total,
            'required_done' => $enrollment->required_done,
            'progress_percent' => $enrollment->progress_percent,
            'quiz_score' => $enrollment->quiz_score,
            'started_at' => $enrollment->started_at?->toIso8601String(),
            'completed_at' => $enrollment->completed_at?->toIso8601String(),
            'cancelled_at' => $enrollment->cancelled_at?->toIso8601String(),
            'last_activity_at' => $enrollment->last_activity_at?->toIso8601String(),
        ];
    }

    /**
     * Per-course counts for a set of courses, in ONE grouped query. Cancelled
     * enrollments are out of every number. Everything but `self_started` is
     * about ASSIGNED people; `self_started` is how many started it from the
     * library (any status).
     *
     * @param  array<int, int>  $courseIds
     * @return array<int, array{assigned: int, not_started: int, in_progress: int, completed: int, overdue: int, self_started: int}>
     */
    public function counts(array $courseIds, ?string $storeCode = null): array
    {
        if ($courseIds === []) {
            return [];
        }

        $open = [CourseEnrollmentStatus::NotStarted->value, CourseEnrollmentStatus::InProgress->value];

        $rows = DB::table('course_enrollments')
            ->select('course_id', 'source', 'status')
            ->selectRaw('COUNT(*) as total')
            ->selectRaw(
                'SUM(CASE WHEN status IN (?, ?) AND due_date < ? THEN 1 ELSE 0 END) as overdue',
                [...$open, now('UTC')->toDateString()],
            )
            ->whereIn('course_id', $courseIds)
            ->where('status', '!=', CourseEnrollmentStatus::Cancelled->value)
            ->when($storeCode, fn ($q, string $code) => $q->where('store_code', $code))
            ->groupBy('course_id', 'source', 'status')
            ->get();

        $counts = [];
        foreach ($rows as $row) {
            $c = $counts[$row->course_id] ??= self::emptyCounts();
            if ($row->source === CourseEnrollmentSource::Self_->value) {
                $c['self_started'] += (int) $row->total;
                $counts[$row->course_id] = $c;

                continue;
            }
            $c['assigned'] += (int) $row->total;
            $c[$row->status] = ($c[$row->status] ?? 0) + (int) $row->total;
            $c['overdue'] += (int) $row->overdue;
            $counts[$row->course_id] = $c;
        }

        return $counts;
    }

    /**
     * @return array{assigned: int, not_started: int, in_progress: int, completed: int, overdue: int, self_started: int}
     */
    private static function emptyCounts(): array
    {
        return ['assigned' => 0, 'not_started' => 0, 'in_progress' => 0, 'completed' => 0, 'overdue' => 0, 'self_started' => 0];
    }
}
