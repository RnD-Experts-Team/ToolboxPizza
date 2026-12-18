<?php

namespace Tests\Feature\Courses;

use App\Enums\CourseEnrollmentStatus;
use App\Enums\CourseStatus;
use App\Enums\QuizQuestionType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsCourseWorld;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * What the learner sees: their list, and one course with lesson states,
 * stream links for open videos, and quizzes without the answers.
 */
class CourseLearningTest extends TestCase
{
    use BuildsCourseWorld, FakesAuthServer, RefreshDatabase;

    private User $learner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildCourseWorld();
        $this->learner = $this->makeUser(1, 'Learner');
        $this->fakeAuthServer($this->learner);
    }

    public function test_the_list_puts_overdue_first_then_nearest_due_and_keeps_completed_apart(): void
    {
        $later = $this->makeCourse(CourseStatus::Published, ['title' => 'Later']);
        $soon = $this->makeCourse(CourseStatus::Published, ['title' => 'Soon']);
        $late = $this->makeCourse(CourseStatus::Published, ['title' => 'Late']);
        $done = $this->makeCourse(CourseStatus::Published, ['title' => 'Done']);
        $this->enroll($this->learner, $later, dueDate: now('UTC')->addDays(20)->toDateString());
        $this->enroll($this->learner, $soon, CourseEnrollmentStatus::InProgress, now('UTC')->addDays(2)->toDateString());
        $this->enroll($this->learner, $late, dueDate: now('UTC')->subDay()->toDateString());
        $this->enroll($this->learner, $done, CourseEnrollmentStatus::Completed);

        // Not listed: cancelled, a draft, an archived course, someone else's.
        $this->enroll($this->learner, $this->makeCourse(CourseStatus::Published, ['title' => 'Cancelled']), CourseEnrollmentStatus::Cancelled);
        $this->enroll($this->learner, $this->makeCourse(CourseStatus::Draft, ['title' => 'Draft']));
        $this->enroll($this->learner, $this->makeCourse(CourseStatus::Archived, ['title' => 'Archived']));
        $this->enroll($this->makeUser(2), $this->makeCourse(CourseStatus::Published, ['title' => 'Theirs']));

        $data = $this->getJson('/api/v1/course-learning', $this->headers())->assertOk()->json('data');

        $this->assertSame(['Late', 'Soon', 'Later'], array_column(array_column($data['to_do'], 'course'), 'title'));
        $this->assertTrue($data['to_do'][0]['enrollment']['is_overdue']);
        $this->assertSame(['Done'], array_column(array_column($data['completed'], 'course'), 'title'));
    }

    public function test_one_course_shows_lesson_states_and_hides_what_is_locked(): void
    {
        $course = $this->makeCourse(CourseStatus::Published);
        $video = $this->addVideoLesson($course, durationSeconds: 300);
        $quiz = $this->addQuizLesson($course, [[QuizQuestionType::Single, 1, [['Yes', true], ['No', false]]]]);
        $last = $this->addVideoLesson($course);
        $enrollment = $this->enroll($this->learner, $course, CourseEnrollmentStatus::InProgress);
        $this->progressFor($enrollment, $video, ['completed_at' => now(), 'max_position' => 280, 'last_position' => 280, 'percent' => 93]);

        $data = $this->getJson("/api/v1/course-learning/{$course->id}", $this->headers())->assertOk()->json('data');
        [$v, $q, $l] = $data['lessons'];

        $this->assertFalse($data['free_mode']);
        $this->assertSame(['done', 'open', 'locked'], [$v['state'], $q['state'], $l['state']]);

        // A done video can be rewatched: it carries its link and resume point.
        $this->assertStringContainsString('signature=', $v['video']['stream_url']);
        $this->assertSame(280, $v['video']['resume_at']);
        $this->assertSame(285, $v['video']['seek_limit']);
        $this->assertTrue($v['video']['completed']);

        // The open quiz has its questions - and NOT the answers.
        $this->assertSame(1, $q['quiz']['next_attempt_no']);
        $this->assertSame(3, $q['quiz']['attempts_left']);
        $this->assertFalse($q['quiz']['answers_revealed']);
        $this->assertArrayNotHasKey('is_correct', $q['quiz']['questions'][0]['options'][0]);

        // The locked lesson carries nothing: no link, no questions.
        $this->assertSame($quiz->id, $l['blocking_lesson_id']);
        $this->assertNull($l['video']);
        $this->assertNull($l['quiz']);
        $this->assertNotNull($last->id);
    }

    public function test_answers_appear_once_the_quiz_is_passed(): void
    {
        $course = $this->makeCourse(CourseStatus::Published);
        $quiz = $this->addQuizLesson($course);
        $enrollment = $this->enroll($this->learner, $course, CourseEnrollmentStatus::InProgress);
        $this->progressFor($enrollment, $quiz, ['completed_at' => now(), 'attempts_used' => 1, 'best_score' => 100]);

        $q = $this->getJson("/api/v1/course-learning/{$course->id}", $this->headers())->json('data.lessons.0.quiz');

        $this->assertTrue($q['answers_revealed']);
        $this->assertSame([true, false], array_column($q['questions'][0]['options'], 'is_correct'));
    }

    public function test_a_completed_course_is_free_mode_with_everything_open(): void
    {
        $course = $this->makeCourse(CourseStatus::Published);
        $this->addVideoLesson($course);
        $this->addVideoLesson($course);
        $this->enroll($this->learner, $course, CourseEnrollmentStatus::Completed);

        $data = $this->getJson("/api/v1/course-learning/{$course->id}", $this->headers())->json('data');

        $this->assertTrue($data['free_mode']);
        $this->assertSame(['open', 'open'], array_column($data['lessons'], 'state'));
        $this->assertNull($data['lessons'][1]['video']['seek_limit']);
    }

    public function test_a_course_the_learner_may_not_see_is_404(): void
    {
        $cancelled = $this->makeCourse(CourseStatus::Published);
        $this->enroll($this->learner, $cancelled, CourseEnrollmentStatus::Cancelled);
        $archived = $this->makeCourse(CourseStatus::Archived);
        $this->enroll($this->learner, $archived);
        $theirs = $this->makeCourse(CourseStatus::Published);
        $this->enroll($this->makeUser(2), $theirs);

        foreach ([$cancelled, $archived, $theirs] as $course) {
            $this->getJson("/api/v1/course-learning/{$course->id}", $this->headers())->assertNotFound();
        }
        $this->getJson('/api/v1/course-learning/999', $this->headers())->assertNotFound();
    }

    public function test_the_stream_link_from_my_course_actually_plays(): void
    {
        Storage::fake('local');
        $course = $this->makeCourse(CourseStatus::Published);
        $video = $this->addVideoLesson($course);
        Storage::disk('local')->put($video->video->path, 'ftyp-bytes');
        $this->enroll($this->learner, $course);

        $url = $this->getJson("/api/v1/course-learning/{$course->id}", $this->headers())->json('data.lessons.0.video.stream_url');

        $response = $this->get($url)->assertOk();
        $this->assertSame('ftyp-bytes', $response->streamedContent());
        $this->assertStringContainsString('u='.$this->learner->id, $url);
    }
}
