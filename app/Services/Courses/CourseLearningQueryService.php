<?php

namespace App\Services\Courses;

use App\Enums\CourseEnrollmentStatus;
use App\Enums\CourseStatus;
use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\CourseLesson;
use App\Models\LessonProgress;
use App\Models\QuizOption;
use App\Models\QuizQuestion;
use App\Models\User;
use App\Services\Courses\Transcoding\CourseVideoTranscodeService;
use Illuminate\Support\Facades\Storage;

/**
 * The learner's reads: "my courses", and one course with everything its
 * screens need - so the player and the quiz need no request of their own.
 *
 * What a learner can never see:
 *  - a course not assigned to them, cancelled, or not published (404);
 *  - a locked lesson's video link or questions;
 *  - the right answers, until the quiz is passed or out of attempts.
 */
class CourseLearningQueryService
{
    public function __construct(
        private readonly LessonAccess $access,
        private readonly QuizService $quizzes,
        private readonly CourseVideoTranscodeService $transcoding,
    ) {}

    /**
     * to_do: assigned and not finished (they have a due date).
     * self_started: public courses they started themselves, not finished.
     * completed: both kinds, finished (`enrollment.source` tells which).
     *
     * @return array{to_do: array<int, array<string, mixed>>, self_started: array<int, array<string, mixed>>, completed: array<int, array<string, mixed>>}
     */
    public function index(User $user): array
    {
        $enrollments = CourseEnrollment::query()
            ->where('user_id', $user->id)
            ->where('status', '!=', CourseEnrollmentStatus::Cancelled->value)
            ->whereHas('course', fn ($q) => $q->where('status', CourseStatus::Published->value))
            ->with(['course' => fn ($q) => $q->with('courseType')->withCount('lessons')])
            ->get();

        [$done, $open] = $enrollments->partition(fn (CourseEnrollment $e) => $e->status === CourseEnrollmentStatus::Completed);
        [$self, $assigned] = $open->partition(fn (CourseEnrollment $e) => $e->isSelfStarted());

        return [
            // Overdue first, then the nearest due date.
            'to_do' => $assigned
                ->sortBy(fn (CourseEnrollment $e) => [$e->isOverdue() ? 0 : 1, $e->due_date?->toDateString() ?? '', $e->id])
                ->map(fn (CourseEnrollment $e) => $this->presentItem($e))
                ->values()->all(),
            // Most recently worked on first.
            'self_started' => $self
                ->sortByDesc(fn (CourseEnrollment $e) => [$e->last_activity_at?->getTimestamp() ?? 0, $e->id])
                ->map(fn (CourseEnrollment $e) => $this->presentItem($e))
                ->values()->all(),
            'completed' => $done
                ->sortByDesc(fn (CourseEnrollment $e) => $e->completed_at?->getTimestamp() ?? 0)
                ->map(fn (CourseEnrollment $e) => $this->presentItem($e))
                ->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function show(User $user, int $courseId): array
    {
        $enrollment = $this->access->enrollmentFor($user, $courseId);
        $enrollment->load(['course' => fn ($q) => $q->with('courseType')->withCount('lessons')]);

        $lessons = CourseLesson::query()
            ->where('course_id', $courseId)
            ->with(['video.qualities', 'questions.options'])
            ->orderBy('position')->orderBy('id')
            ->get();

        $progress = LessonProgress::query()
            ->where('enrollment_id', $enrollment->id)
            ->get()
            ->keyBy('lesson_id');

        $doneIds = $progress->filter(fn (LessonProgress $p) => $p->completed_at !== null)->keys()->map(fn ($id) => (int) $id)->all();
        $states = $this->access->states($enrollment, $lessons, $doneIds);
        $free = $this->access->isFreeMode($enrollment);

        return $this->presentItem($enrollment) + [
            'free_mode' => $free,
            // Every lesson open from the start (self-started, course set to any order).
            'any_order' => $this->access->isAnyOrder($enrollment),
            'lessons' => $lessons->map(fn (CourseLesson $l) => $this->presentLesson(
                $l,
                $states[$l->id],
                $progress->get($l->id),
                $free,
                $user,
            ))->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentItem(CourseEnrollment $enrollment): array
    {
        return [
            'course' => $this->presentCourse($enrollment->course),
            'enrollment' => $this->presentEnrollment($enrollment),
        ];
    }

    /**
     * The learner's view of a course (my courses, the library).
     *
     * @return array<string, mixed>
     */
    public function presentCourse(Course $course): array
    {
        return [
            'id' => $course->id,
            'title' => $course->title,
            'description' => $course->description,
            'course_type' => $course->courseType?->present(),
            'cover_url' => $course->cover_path
                ? Storage::disk((string) config('toolbox.courses.cover_disk'))->url($course->cover_path)
                : null,
            'lessons_count' => $course->lessons_count,
            'is_public' => $course->is_public,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function presentEnrollment(CourseEnrollment $enrollment): array
    {
        return [
            'id' => $enrollment->id,
            // assigned (has a due date) | self (started from the library, no due date)
            'source' => $enrollment->source->value,
            'status' => $enrollment->status->value,
            'due_date' => $enrollment->due_date?->toDateString(),
            'is_overdue' => $enrollment->isOverdue(),
            'progress_percent' => $enrollment->progress_percent,
            'required_done' => $enrollment->required_done,
            'required_total' => $enrollment->required_total,
            'quiz_score' => $enrollment->quiz_score,
            'started_at' => $enrollment->started_at?->toIso8601String(),
            'completed_at' => $enrollment->completed_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array{state: string, blocking_lesson_id: ?int}  $state
     * @return array<string, mixed>
     */
    private function presentLesson(CourseLesson $lesson, array $state, ?LessonProgress $progress, bool $free, User $user): array
    {
        $data = [
            'id' => $lesson->id,
            'type' => $lesson->type->value,
            'title' => $lesson->title,
            'position' => $lesson->position,
            'is_required' => $lesson->is_required,
            'state' => $state['state'],
            'blocking_lesson_id' => $state['blocking_lesson_id'],
            'video' => null,
            'quiz' => null,
        ];

        // A locked lesson carries nothing that could be used to get around the lock.
        if ($state['state'] === LessonAccess::LOCKED) {
            return $data;
        }

        if ($lesson->isVideo() && $lesson->video) {
            $max = $progress?->max_position ?? 0;

            // Low to high; `high` is always there. `stream_url` is the high one.
            $qualities = $this->transcoding->presentQualities($lesson->video, $user->id);

            $data['video'] = [
                'duration_seconds' => $lesson->video->duration_seconds,
                'stream_url' => end($qualities)['stream_url'],
                'qualities' => $qualities,
                'stream_expires_at' => now()->addMinutes((int) config('toolbox.courses.stream_url_minutes'))->toIso8601String(),
                'resume_at' => min($progress?->last_position ?? 0, $free ? PHP_INT_MAX : $max),
                'max_position' => $max,
                // The seek bar stops here; null = free mode, no limit.
                'seek_limit' => $free ? null : $max + (int) config('toolbox.courses.seek_tolerance_seconds'),
                'percent' => $progress?->percent ?? 0,
                'completed' => $progress?->completed_at !== null,
            ];
        }

        if ($lesson->isQuiz()) {
            $used = $progress?->attempts_used ?? 0;
            $allowed = (int) $lesson->max_attempts + (int) ($progress?->extra_attempts ?? 0);
            $reveal = $progress !== null && $this->quizzes->mayReveal($lesson, $progress);

            $data['quiz'] = [
                'pass_percent' => $lesson->pass_percent,
                'attempts_used' => $used,
                'attempts_left' => max(0, $allowed - $used),
                'next_attempt_no' => $used + 1,
                'best_score' => $progress?->best_score,
                'passed' => $progress?->completed_at !== null,
                'answers_revealed' => $reveal,
                'questions' => $lesson->questions->map(fn (QuizQuestion $q) => [
                    'id' => $q->id,
                    'type' => $q->type->value,
                    'text' => $q->text,
                    'points' => $q->points,
                    'options' => $q->options->map(fn (QuizOption $o) => ['id' => $o->id, 'text' => $o->text]
                        // The right answer exists in this payload only once revealed.
                        + ($reveal ? ['is_correct' => $o->is_correct] : []))->all(),
                ])->all(),
            ];
        }

        return $data;
    }
}
