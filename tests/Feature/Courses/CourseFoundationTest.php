<?php

namespace Tests\Feature\Courses;

use App\Enums\CourseEnrollmentStatus;
use App\Enums\CourseLessonType;
use App\Enums\CourseStatus;
use App\Enums\QuizQuestionType;
use App\Exceptions\CourseException;
use App\Models\CourseEnrollment;
use App\Models\QuizAttempt;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\BuildsCourseWorld;
use Tests\TestCase;

/**
 * Phase 1: the schema, the models and their relations, the config and the error
 * shape - everything later phases stand on.
 */
class CourseFoundationTest extends TestCase
{
    use BuildsCourseWorld, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildCourseWorld();
    }

    public function test_all_eleven_tables_exist_without_the_removed_columns(): void
    {
        foreach ([
            'courses', 'course_videos', 'course_lessons', 'quiz_questions', 'quiz_options',
            'course_assignments', 'course_assignment_targets', 'course_enrollments', 'lesson_progress',
            'quiz_attempts', 'quiz_attempt_answers',
        ] as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }

        // Removed in the schema review.
        $this->assertFalse(Schema::hasColumns('courses', ['published_at']));
        $this->assertFalse(Schema::hasColumns('courses', ['archived_at']));
        $this->assertFalse(Schema::hasColumns('courses', ['updated_by']));
        $this->assertFalse(Schema::hasColumns('course_videos', ['storage_disk']));
        $this->assertFalse(Schema::hasColumns('course_videos', ['uploaded_by']));

        // Overdue is computed, never stored.
        $this->assertFalse(Schema::hasColumns('course_enrollments', ['is_overdue']));
    }

    public function test_no_json_columns_remain_and_their_tables_replace_them(): void
    {
        // Option 1: watched = the furthest point; the cheat tally is kept.
        $this->assertFalse(Schema::hasColumn('lesson_progress', 'segments'));
        $this->assertTrue(Schema::hasColumns('lesson_progress', ['skip_attempts', 'ignored_seconds']));

        // Option 2: the picks of an assignment are rows.
        foreach (['user_ids', 'stores', 'roles'] as $column) {
            $this->assertFalse(Schema::hasColumn('course_assignments', $column), $column);
        }
        $this->assertTrue(Schema::hasColumns('course_assignment_targets', ['assignment_id', 'kind', 'value']));

        // Option 3: the answers of an attempt are rows.
        $this->assertFalse(Schema::hasColumn('quiz_attempts', 'answers'));
        $this->assertFalse(Schema::hasColumn('quiz_attempts', 'points'));
        $this->assertTrue(Schema::hasColumns('quiz_attempt_answers', ['attempt_id', 'question_id', 'option_id', 'points']));

        // Not one json column left in any course table.
        foreach (['courses', 'course_videos', 'course_lessons', 'quiz_questions', 'quiz_options', 'course_assignments',
            'course_assignment_targets', 'course_enrollments', 'lesson_progress', 'quiz_attempts', 'quiz_attempt_answers'] as $table) {
            foreach (Schema::getColumns($table) as $column) {
                $this->assertNotSame('json', strtolower((string) $column['type_name']), "{$table}.{$column['name']}");
            }
        }
    }

    public function test_a_full_course_loads_through_its_relations_in_order(): void
    {
        $course = $this->makeCourse();
        $video = $this->addVideoLesson($course, 300);
        $quiz = $this->addQuizLesson($course, [
            [QuizQuestionType::Single, 1, [['A', true], ['B', false]]],
            [QuizQuestionType::Multiple, 2, [['C', true], ['D', true], ['E', false]]],
        ]);

        $course = $course->fresh()->load('lessons.video', 'lessons.questions.options');

        $this->assertSame(CourseStatus::Published, $course->status);
        $this->assertSame([$video->id, $quiz->id], $course->lessons->pluck('id')->all());
        $this->assertSame(CourseLessonType::Video, $course->lessons[0]->type);
        $this->assertSame(300, $course->lessons[0]->video->duration_seconds);
        $this->assertTrue($course->lessons[1]->isQuiz());
        $this->assertSame(80, $course->lessons[1]->pass_percent);
        $this->assertSame(3, $course->lessons[1]->max_attempts);

        $questions = $course->lessons[1]->questions;
        $this->assertSame([QuizQuestionType::Single, QuizQuestionType::Multiple], $questions->pluck('type')->all());
        $this->assertSame(['C', 'D', 'E'], $questions[1]->options->pluck('text')->all());
        $this->assertSame([true, true, false], $questions[1]->options->pluck('is_correct')->all());
    }

    public function test_a_removed_lesson_leaves_the_course_but_its_history_still_resolves(): void
    {
        $course = $this->makeCourse();
        $first = $this->addVideoLesson($course);
        $second = $this->addVideoLesson($course);
        $learner = $this->makeUser(1);
        $enrollment = $this->enroll($learner, $course, CourseEnrollmentStatus::InProgress);
        $progress = $this->progressFor($enrollment, $first, ['watched_seconds' => 120]);

        $first->delete();

        $this->assertSame([$second->id], $course->lessons()->pluck('id')->all());
        $this->assertSame($first->id, $progress->fresh()->lesson->id);
        $this->assertTrue($progress->fresh()->lesson->trashed());
        $this->assertSame($first->id, $first->video->fresh()->lesson->id);
    }

    public function test_one_person_has_one_enrollment_per_course(): void
    {
        $course = $this->makeCourse();
        $learner = $this->makeUser(1);
        $this->enroll($learner, $course);

        $this->expectException(UniqueConstraintViolationException::class);

        CourseEnrollment::query()->create([
            'course_id' => $course->id,
            'user_id' => $learner->id,
            'assignment_id' => $this->makeAssignment($course)->id,
            'due_date' => now('UTC')->addDay()->toDateString(),
        ]);
    }

    public function test_one_lesson_has_one_progress_row_per_enrollment(): void
    {
        $course = $this->makeCourse();
        $lesson = $this->addVideoLesson($course);
        $enrollment = $this->enroll($this->makeUser(1), $course);
        $this->progressFor($enrollment, $lesson);

        $this->expectException(UniqueConstraintViolationException::class);

        $this->progressFor($enrollment, $lesson);
    }

    public function test_the_same_attempt_number_cannot_be_stored_twice(): void
    {
        $course = $this->makeCourse();
        $quiz = $this->addQuizLesson($course);
        $enrollment = $this->enroll($this->makeUser(1), $course, CourseEnrollmentStatus::InProgress);
        $progress = $this->progressFor($enrollment, $quiz);

        $attempt = fn () => QuizAttempt::query()->create([
            'lesson_progress_id' => $progress->id,
            'enrollment_id' => $enrollment->id,
            'lesson_id' => $quiz->id,
            'user_id' => $enrollment->user_id,
            'attempt_no' => 1,
            'score' => 0,
            'passed' => false,
            'submitted_at' => now('UTC'),
        ]);

        $attempt();

        $this->expectException(UniqueConstraintViolationException::class);
        $attempt();
    }

    public function test_new_rows_get_safe_defaults(): void
    {
        $course = $this->makeCourse(CourseStatus::Draft);
        $lesson = $this->addVideoLesson($course);
        $enrollment = $this->enroll($this->makeUser(1), $course);
        $progress = $this->progressFor($enrollment, $lesson)->fresh();

        $this->assertSame(CourseEnrollmentStatus::NotStarted, $enrollment->fresh()->status);
        $this->assertSame(0, $enrollment->fresh()->progress_percent);
        $this->assertSame(0, $progress->max_position);
        $this->assertSame(0, $progress->skip_attempts);
        $this->assertSame(0, $progress->ignored_seconds);
        $this->assertSame(0, $progress->watched_seconds);
        $this->assertSame(0, $progress->attempts_used);
        $this->assertFalse($progress->isCompleted());
        $this->assertNull($progress->best_score);
    }

    public function test_overdue_is_open_and_past_due_and_computed_the_same_in_php_and_sql(): void
    {
        $course = $this->makeCourse();
        $yesterday = now('UTC')->subDay()->toDateString();
        $today = now('UTC')->toDateString();

        $late = $this->enroll($this->makeUser(1), $course, CourseEnrollmentStatus::InProgress, $yesterday);
        $lateNotStarted = $this->enroll($this->makeUser(2), $course, CourseEnrollmentStatus::NotStarted, $yesterday);
        $dueToday = $this->enroll($this->makeUser(3), $course, CourseEnrollmentStatus::NotStarted, $today);
        $doneLate = $this->enroll($this->makeUser(4), $course, CourseEnrollmentStatus::Completed, $yesterday);
        $cancelledLate = $this->enroll($this->makeUser(5), $course, CourseEnrollmentStatus::Cancelled, $yesterday);

        $this->assertTrue($late->isOverdue());
        $this->assertTrue($lateNotStarted->isOverdue());
        $this->assertFalse($dueToday->isOverdue(), 'due today is not late until tomorrow');
        $this->assertFalse($doneLate->isOverdue(), 'completed is never overdue');
        $this->assertFalse($cancelledLate->isOverdue(), 'cancelled is never overdue');

        $this->assertEqualsCanonicalizing(
            [$late->id, $lateNotStarted->id],
            CourseEnrollment::query()->overdue()->pluck('id')->all(),
        );
        $this->assertSame(4, CourseEnrollment::query()->active()->count());
        $this->assertSame(3, CourseEnrollment::query()->open()->count());
    }

    public function test_the_fixed_rules_are_in_config(): void
    {
        $this->assertSame(90, config('toolbox.courses.completion_threshold'));
        $this->assertSame('local', config('toolbox.courses.video_disk'), 'videos stay on the private disk');
        $this->assertSame(240, config('toolbox.courses.stream_url_minutes'));
        $this->assertSame(80, config('toolbox.courses.quiz_pass_percent'));
        $this->assertSame(3, config('toolbox.courses.quiz_max_attempts'));
        $this->assertFalse(config('toolbox.courses.notifications.enabled'), 'off in tests (phpunit.xml)');
    }

    public function test_course_errors_render_in_the_toolbox_shape(): void
    {
        $response = CourseException::statusTransition(CourseStatus::Draft, CourseStatus::Archived)->render();

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame([
            'message' => 'A Draft course cannot move to Archived.',
            'error' => [
                'code' => 'COURSE_STATUS_TRANSITION',
                'from' => 'draft',
                'to' => 'archived',
                'allowed' => ['published'],
            ],
        ], $response->getData(true));

        $missing = CourseException::videoUploadIncomplete([2, 5])->render();
        $this->assertSame(422, $missing->getStatusCode());
        $this->assertSame(['code' => 'VIDEO_UPLOAD_INCOMPLETE', 'missing' => [2, 5]], $missing->getData(true)['error']);
    }
}
