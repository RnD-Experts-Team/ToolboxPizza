<?php

namespace App\Services\Courses;

use App\Enums\CourseLessonType;
use App\Enums\CourseStatus;
use App\Enums\QuizQuestionType;
use App\Exceptions\CourseException;
use App\Jobs\RecalculateCourseEnrollmentsJob;
use App\Models\Course;
use App\Models\CourseLesson;
use App\Models\CourseType;
use App\Models\CourseVideo;
use App\Models\LessonProgress;
use App\Models\QuizAttempt;
use App\Models\User;
use App\Services\Courses\Transcoding\CourseVideoTranscodeService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Every write to a course and its lessons.
 *
 * House rules enforced here:
 *  - an archived course is read-only (COURSE_ARCHIVED) until restored;
 *  - a published course must ALWAYS stay publishable: an edit that would
 *    leave it with no lessons or no required lesson is refused (COURSE_NOT_READY);
 *  - a video nobody has started can be replaced; after that, add a new lesson;
 *  - quiz questions can be replaced until the first attempt; after that, add a new quiz;
 *  - when a published course's required lessons change, every open enrollment
 *    is recounted in the background (RecalculateCourseEnrollmentsJob, after commit).
 *
 * Positions are kept gap-free (1..n over the live lessons). Every structural
 * write locks the course row first, so two admins adding lessons at once
 * cannot get the same position.
 */
class CourseService
{
    public function __construct(
        private readonly CourseVideoUploadService $uploads,
        private readonly CourseVideoTranscodeService $transcoding,
        private readonly CourseAnnouncementService $announcements,
    ) {}

    // ── Course ─────────────────────────────────────────────────────────────

    /**
     * @param  array{title: string, description?: ?string, course_type_id?: ?int, is_public?: bool, public_in_order?: bool}  $data
     */
    public function create(User $by, array $data, ?UploadedFile $cover = null): Course
    {
        $typeId = $this->pickType($data['course_type_id'] ?? null, null);
        $coverPath = $cover ? $this->storeCover($cover) : null;

        try {
            return Course::query()->create([
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
                'course_type_id' => $typeId,
                'cover_path' => $coverPath,
                'status' => CourseStatus::Draft,
                'is_public' => (bool) ($data['is_public'] ?? false),
                'public_in_order' => (bool) ($data['public_in_order'] ?? true),
                'created_by' => $by->id,
            ]);
        } catch (Throwable $e) {
            $this->deleteCover($coverPath);

            throw $e;
        }
    }

    /**
     * A partial update. Order inside one request: fields and cover, then the
     * lesson order, then the status move - so "fix and publish" in one call
     * publishes the fixed course.
     *
     * @param  array<string, mixed>  $data  validated CourseUpdateRequest data
     */
    public function update(Course $course, array $data, ?UploadedFile $cover = null): Course
    {
        $target = isset($data['status']) ? CourseStatus::from($data['status']) : null;
        $edits = array_intersect_key($data, array_flip(['title', 'description', 'course_type_id', 'lesson_order', 'remove_cover', 'is_public', 'public_in_order'])) !== [] || $cover !== null;

        $newCover = $cover ? $this->storeCover($cover) : null;
        $oldCover = null;

        try {
            $course = DB::transaction(function () use ($course, $data, $target, $edits, $newCover, &$oldCover) {
                $course = $this->lockCourse($course->id);

                // An archived course takes edits only in the request that restores it.
                $restoring = $course->status === CourseStatus::Archived && $target === CourseStatus::Published;
                if ($edits && ! $course->status->isEditable() && ! $restoring) {
                    throw CourseException::archived();
                }

                if (array_key_exists('title', $data)) {
                    $course->title = $data['title'];
                }
                if (array_key_exists('description', $data)) {
                    $course->description = $data['description'];
                }
                if (array_key_exists('course_type_id', $data)) {
                    $course->course_type_id = $this->pickType($data['course_type_id'], $course->course_type_id);
                }
                if (array_key_exists('is_public', $data)) {
                    $course->is_public = (bool) $data['is_public'];
                }
                if (array_key_exists('public_in_order', $data)) {
                    $course->public_in_order = (bool) $data['public_in_order'];
                }
                if ($newCover !== null) {
                    $oldCover = $course->cover_path;
                    $course->cover_path = $newCover;
                } elseif (! empty($data['remove_cover'])) {
                    $oldCover = $course->cover_path;
                    $course->cover_path = null;
                }

                if (isset($data['lesson_order'])) {
                    $this->reorder($course, array_map('intval', $data['lesson_order']));
                }

                // Sending the current status again is a no-op, not an error: a
                // form that posts every field must not fail on it.
                if ($target !== null && $target !== $course->status) {
                    if (! $course->status->canTransitionTo($target)) {
                        throw CourseException::statusTransition($course->status, $target);
                    }
                    if ($target === CourseStatus::Published) {
                        $this->assertReady($course);
                    }
                    $course->status = $target;
                }

                // Touch even when only the lesson order changed: the list sorts on it.
                $course->updated_at = now();
                $course->save();

                // What the assigned people's announcement says (in the same transaction, via the outbox).
                if ($course->wasChanged(['title', 'description', 'course_type_id', 'status', 'is_public'])) {
                    $this->announcements->refresh($course);
                }

                return $course;
            });
        } catch (Throwable $e) {
            $this->deleteCover($newCover);

            throw $e;
        }

        $this->deleteCover($oldCover);

        return $course;
    }

    // ── Lessons ────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $data  validated CourseLessonStoreRequest data
     */
    public function addLesson(Course $course, User $by, array $data): CourseLesson
    {
        $this->assertEditable($course);

        $type = CourseLessonType::from($data['type']);

        if ($type === CourseLessonType::Quiz) {
            $questions = $this->normaliseQuestions($data['questions']);

            return DB::transaction(function () use ($course, $data, $questions) {
                $course = $this->lockEditableCourse($course->id);

                $lesson = CourseLesson::query()->create([
                    'course_id' => $course->id,
                    'type' => CourseLessonType::Quiz,
                    'title' => $data['title'],
                    'position' => $this->nextPosition($course),
                    'is_required' => (bool) ($data['is_required'] ?? true),
                    'pass_percent' => (int) ($data['pass_percent'] ?? config('toolbox.courses.quiz_pass_percent')),
                    'max_attempts' => (int) ($data['max_attempts'] ?? config('toolbox.courses.quiz_max_attempts')),
                ]);
                $this->writeQuestions($lesson, $questions);

                $this->structureChanged($course);

                return $lesson;
            });
        }

        return $this->withUploadedVideo($by, $data, function (AssembledVideo $file, array $upload) use ($course, $data) {
            $course = $this->lockEditableCourse($course->id);

            $lesson = CourseLesson::query()->create([
                'course_id' => $course->id,
                'type' => CourseLessonType::Video,
                'title' => $data['title'],
                'position' => $this->nextPosition($course),
                'is_required' => (bool) ($data['is_required'] ?? true),
                'video_id' => $this->createVideoRow($file, $upload)->id,
            ]);

            $this->structureChanged($course);

            return $lesson;
        });
    }

    /**
     * @param  array<string, mixed>  $data  validated CourseLessonUpdateRequest data
     */
    public function updateLesson(CourseLesson $lesson, User $by, array $data): CourseLesson
    {
        $this->assertEditable($lesson->course);
        $this->refuseOtherTypeFields($lesson, $data);

        $questions = isset($data['questions']) ? $this->normaliseQuestions($data['questions']) : null;

        // Cheap guards before any assembling or writing; re-checked under the lock.
        if ($questions !== null) {
            $this->assertQuizNotAttempted($lesson);
        }
        if (isset($data['upload_uuid'])) {
            $this->assertVideoNotStarted($lesson);
        }

        $apply = function (?AssembledVideo $file, array $upload = []) use ($lesson, $data, $questions) {
            $course = $this->lockEditableCourse($lesson->course_id);
            $lesson = CourseLesson::query()->whereKey($lesson->id)->firstOrFail();
            $requiredBefore = $lesson->is_required;

            if (array_key_exists('title', $data)) {
                $lesson->title = $data['title'];
            }
            if (array_key_exists('is_required', $data)) {
                $lesson->is_required = (bool) $data['is_required'];
            }
            if ($lesson->isQuiz()) {
                foreach (['pass_percent', 'max_attempts'] as $field) {
                    if (array_key_exists($field, $data)) {
                        $lesson->{$field} = (int) $data[$field];
                    }
                }
            }

            if ($questions !== null) {
                $this->assertQuizNotAttempted($lesson);
                $lesson->questions()->delete();
                $this->writeQuestions($lesson, $questions);
            }

            if ($file !== null) {
                $this->assertVideoNotStarted($lesson);
                // The old course_videos row is left for courses:prune-uploads:
                // nothing points at it any more.
                $lesson->video_id = $this->createVideoRow($file, $upload)->id;
            }

            $lesson->save();

            if ($lesson->is_required !== $requiredBefore) {
                $this->assertStillReady($course);
                $this->structureChanged($course);
            }

            return $lesson;
        };

        return isset($data['upload_uuid'])
            ? $this->withUploadedVideo($by, $data, $apply)
            : DB::transaction(fn () => $apply(null));
    }

    /**
     * Soft delete: people's progress and attempts on it stay readable. The
     * positions after it close up.
     */
    public function removeLesson(CourseLesson $lesson): void
    {
        $this->assertEditable($lesson->course);

        DB::transaction(function () use ($lesson) {
            $course = $this->lockEditableCourse($lesson->course_id);

            CourseLesson::query()->whereKey($lesson->id)->firstOrFail()->delete();
            $this->renumber($course);

            $this->assertStillReady($course);
            $this->structureChanged($course);
        });
    }

    // ── Readiness ──────────────────────────────────────────────────────────

    /**
     * What stops this course from being published. Empty = ready.
     *
     * @return array<int, array{problem: string, lesson_id?: int}>
     */
    public function problems(Course $course): array
    {
        $lessons = CourseLesson::query()->where('course_id', $course->id)->withCount('questions')->get();

        if ($lessons->isEmpty()) {
            return [['problem' => 'no_lessons']];
        }

        $problems = [];
        if (! $lessons->contains('is_required', true)) {
            // With nothing required, every enrollment would be complete on arrival.
            $problems[] = ['problem' => 'no_required_lessons'];
        }

        foreach ($lessons as $lesson) {
            if ($lesson->isVideo() && $lesson->video_id === null) {
                $problems[] = ['problem' => 'video_missing', 'lesson_id' => $lesson->id];
            }
            if ($lesson->isQuiz() && $lesson->questions_count === 0) {
                $problems[] = ['problem' => 'quiz_without_questions', 'lesson_id' => $lesson->id];
            }
        }

        return $problems;
    }

    private function assertReady(Course $course): void
    {
        $problems = $this->problems($course);
        if ($problems !== []) {
            throw CourseException::notReady($problems);
        }
    }

    /** A published course must never be left unpublishable by an edit. */
    private function assertStillReady(Course $course): void
    {
        if ($course->status === CourseStatus::Published) {
            $this->assertReady($course);
        }
    }

    // ── Internals ──────────────────────────────────────────────────────────

    private function lockCourse(int $courseId): Course
    {
        return Course::query()->lockForUpdate()->findOrFail($courseId);
    }

    private function lockEditableCourse(int $courseId): Course
    {
        $course = $this->lockCourse($courseId);
        $this->assertEditable($course);

        return $course;
    }

    private function assertEditable(Course $course): void
    {
        if (! $course->status->isEditable()) {
            throw CourseException::archived();
        }
    }

    /**
     * Applies a new order: exactly the course's live lesson ids, each once.
     *
     * @param  array<int, int>  $order
     */
    private function reorder(Course $course, array $order): void
    {
        $current = CourseLesson::query()->where('course_id', $course->id)->pluck('id')->all();

        $unknown = array_values(array_unique(array_merge(
            array_diff($order, $current),
            array_keys(array_filter(array_count_values($order), fn (int $n) => $n > 1)),
        )));
        $missing = array_values(array_diff($current, $order));

        if ($unknown !== [] || $missing !== []) {
            throw CourseException::lessonOrderMismatch($missing, $unknown);
        }

        foreach ($order as $i => $lessonId) {
            CourseLesson::query()->whereKey($lessonId)->update(['position' => $i + 1]);
        }
    }

    private function renumber(Course $course): void
    {
        $ids = CourseLesson::query()->where('course_id', $course->id)
            ->orderBy('position')->orderBy('id')->pluck('id');

        foreach ($ids as $i => $id) {
            CourseLesson::query()->whereKey($id)->where('position', '!=', $i + 1)->update(['position' => $i + 1]);
        }
    }

    private function nextPosition(Course $course): int
    {
        return (int) CourseLesson::query()->where('course_id', $course->id)->max('position') + 1;
    }

    /**
     * Only a published course has enrollments to recount. After commit, so the
     * job reads the new lessons.
     */
    private function structureChanged(Course $course): void
    {
        if ($course->status === CourseStatus::Published) {
            RecalculateCourseEnrollmentsJob::dispatch($course->id)->afterCommit();
        }
    }

    /**
     * Takes a COMPLETE upload (POST media/video/uploads + its chunks, already
     * assembled and checked) and runs $write inside a transaction with it.
     * Locked per uploader + upload uuid, so a double click cannot turn one
     * upload into two lessons.
     *
     *  - write succeeds → the upload record is released (the file now belongs
     *    to its course_videos row);
     *  - write fails    → the upload stays complete, so the admin can retry
     *    with the same uuid without uploading again.
     *
     * @template T
     *
     * @param  callable(AssembledVideo, array<string, mixed>): T  $write
     * @return T
     */
    private function withUploadedVideo(User $by, array $data, callable $write): mixed
    {
        $uuid = strtolower((string) $data['upload_uuid']);
        $lock = Cache::lock("course-upload:{$by->id}:{$uuid}", 1800);

        if (! $lock->get()) {
            throw CourseException::videoUploadBusy();
        }

        try {
            [$file, $upload] = $this->uploads->completed($by->id, $uuid);

            $result = DB::transaction(fn () => $write($file, $upload));

            $this->uploads->release($by->id, $uuid);

            return $result;
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  array<string, mixed>  $upload  the upload's meta: what the browser read from the file
     */
    private function createVideoRow(AssembledVideo $file, array $upload): CourseVideo
    {
        $video = CourseVideo::query()->create([
            'path' => $file->path,
            'file_name' => (string) $upload['file_name'],
            'mime_type' => $file->mimeType,
            'size_bytes' => $file->sizeBytes,
            'duration_seconds' => (int) $upload['duration_seconds'],
            'width' => $upload['width'] ?? null,
            'height' => $upload['height'] ?? null,
        ]);

        // Lower qualities from the transcoding server, sent after commit (no-op when off).
        $this->transcoding->queue($video);

        return $video;
    }

    private function assertVideoNotStarted(CourseLesson $lesson): void
    {
        if (LessonProgress::query()->where('lesson_id', $lesson->id)->exists()) {
            throw CourseException::lessonHasProgress();
        }
    }

    private function assertQuizNotAttempted(CourseLesson $lesson): void
    {
        if (QuizAttempt::query()->where('lesson_id', $lesson->id)->exists()) {
            throw CourseException::quizLocked();
        }
    }

    /**
     * Quiz fields on a video lesson, or a video on a quiz, are a client bug -
     * say which field, the way validation would.
     */
    private function refuseOtherTypeFields(CourseLesson $lesson, array $data): void
    {
        $foreign = $lesson->isVideo()
            ? ['pass_percent', 'max_attempts', 'questions']
            : ['upload_uuid'];

        $sent = array_values(array_intersect($foreign, array_keys($data)));
        if ($sent !== []) {
            $kind = $lesson->isVideo() ? 'a video' : 'a quiz';

            throw ValidationException::withMessages(
                array_fill_keys($sent, "This field does not apply to {$kind} lesson."),
            );
        }
    }

    /**
     * Checks what validation cannot: the right number of correct options per
     * question type. Returns the questions with defaults filled in.
     *
     * @param  array<int, array<string, mixed>>  $questions
     * @return array<int, array{type: QuizQuestionType, text: string, points: int, options: array<int, array{text: string, is_correct: bool}>}>
     */
    private function normaliseQuestions(array $questions): array
    {
        $clean = [];

        foreach (array_values($questions) as $i => $q) {
            $type = QuizQuestionType::from($q['type']);
            $options = array_map(fn (array $o) => [
                'text' => (string) $o['text'],
                'is_correct' => (bool) $o['is_correct'],
            ], array_values($q['options']));

            $correct = count(array_filter($options, fn (array $o) => $o['is_correct']));

            if ($type === QuizQuestionType::Single && $correct !== 1) {
                throw CourseException::quizInvalid('single_needs_one_correct', $i);
            }
            if ($type === QuizQuestionType::Multiple && $correct < 1) {
                throw CourseException::quizInvalid('multiple_needs_a_correct', $i);
            }

            $clean[] = [
                'type' => $type,
                'text' => (string) $q['text'],
                'points' => (int) ($q['points'] ?? 1),
                'options' => $options,
            ];
        }

        return $clean;
    }

    /**
     * @param  array<int, array{type: QuizQuestionType, text: string, points: int, options: array<int, array{text: string, is_correct: bool}>}>  $questions
     */
    private function writeQuestions(CourseLesson $lesson, array $questions): void
    {
        foreach ($questions as $q => $question) {
            $row = $lesson->questions()->create([
                'type' => $question['type'],
                'text' => $question['text'],
                'points' => $question['points'],
                'position' => $q + 1,
            ]);

            foreach ($question['options'] as $o => $option) {
                $row->options()->create($option + ['position' => $o + 1]);
            }
        }
    }

    /**
     * The type a course may get: none, a live type, or the deleted type it
     * already has (a form that posts every field keeps it). A deleted type
     * cannot be newly picked.
     */
    private function pickType(mixed $id, ?int $current): ?int
    {
        if ($id === null || $id === '') {
            return null;
        }
        $id = (int) $id;
        if ($id === $current) {
            return $id;
        }
        $type = CourseType::withTrashed()->find($id);
        if (! $type || $type->trashed()) {
            throw ValidationException::withMessages(['course_type_id' => 'This type was deleted. Pick another one.']);
        }

        return $id;
    }

    private function storeCover(UploadedFile $cover): string
    {
        return $cover->store('course-covers', (string) config('toolbox.courses.cover_disk'));
    }

    private function deleteCover(?string $path): void
    {
        if ($path !== null) {
            Storage::disk((string) config('toolbox.courses.cover_disk'))->delete($path);
        }
    }
}
