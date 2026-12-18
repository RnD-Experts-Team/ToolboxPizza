<?php

namespace Tests\Feature\Courses;

use App\Enums\CourseEnrollmentStatus;
use App\Enums\CourseStatus;
use App\Models\Course;
use App\Models\CourseEnrollment;
use App\Models\QuizAttempt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use OpenSpout\Reader\XLSX\Reader;
use Tests\Concerns\BuildsCourseWorld;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * HQ's reports: the summary must match the rows exactly, the filters narrow
 * the table (only `store` changes the summary), and the export is the table.
 */
class CourseReportTest extends TestCase
{
    use BuildsCourseWorld, FakesAuthServer, RefreshDatabase;

    private Course $course;

    private string $downtown;

    private string $uptown;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildCourseWorld();
        $this->fakeAuthServer($this->trainer);
        $this->course = $this->makeCourse(CourseStatus::Published);
        $this->downtown = $this->store->store_number;
        $this->uptown = $this->otherStore->store_number;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function row(int $userId, string $name, CourseEnrollmentStatus $status, string $due, string $store, array $attributes = []): CourseEnrollment
    {
        $enrollment = $this->enroll($this->makeUser($userId, $name), $this->course, $status, $due, $store);
        $enrollment->update($attributes);

        return $enrollment;
    }

    /** A small, known world: 6 active + 1 cancelled. */
    private function seedKnownRows(): void
    {
        $past = now('UTC')->subDays(3)->toDateString();
        $future = now('UTC')->addDays(5)->toDateString();
        $dueEarly = now('UTC')->subDays(10)->toDateString();

        $this->row(1, 'Amal', CourseEnrollmentStatus::NotStarted, $past, $this->downtown);                     // overdue
        $this->row(2, 'Basel', CourseEnrollmentStatus::InProgress, $past, $this->downtown, ['progress_percent' => 50, 'quiz_score' => 60]); // overdue
        $this->row(3, 'Carla', CourseEnrollmentStatus::InProgress, $future, $this->uptown, ['progress_percent' => 80]);
        $this->row(4, 'Dana', CourseEnrollmentStatus::Completed, $future, $this->downtown, [
            'completed_at' => now('UTC')->subDay(), 'progress_percent' => 100, 'quiz_score' => 90,
        ]);                                                                                                       // on time
        $this->row(5, 'Eli', CourseEnrollmentStatus::Completed, $dueEarly, $this->uptown, [
            'completed_at' => now('UTC')->subDays(2), 'progress_percent' => 100, 'quiz_score' => 100,
        ]);                                                                                                       // late
        $this->row(6, 'Fadi', CourseEnrollmentStatus::NotStarted, $future, $this->uptown);
        $this->row(7, 'Gone', CourseEnrollmentStatus::Cancelled, $past, $this->downtown);
    }

    public function test_the_summary_counts_exactly_and_leaves_out_cancelled(): void
    {
        $this->seedKnownRows();

        $summary = $this->getJson("/api/v1/course-reports/{$this->course->id}", $this->headers())->assertOk()->json('data.summary');

        $this->assertSame([
            'assigned' => 6,
            'not_started' => 2,
            'in_progress' => 2,
            'completed' => 2,
            'overdue' => 2,
            'completion_percent' => 33.3,
            'completed_on_time' => 1,
            'on_time_percent' => 50,
            'average_quiz_score' => 83.33,   // (60 + 90 + 100) / 3
        ], $summary);
    }

    public function test_only_the_store_filter_changes_the_summary(): void
    {
        $this->seedKnownRows();

        $all = $this->getJson("/api/v1/course-reports/{$this->course->id}?status=completed&search=dana", $this->headers())->json('data.summary');
        $this->assertSame(6, $all['assigned'], 'status and search narrow the table, not the summary');

        $downtown = $this->getJson("/api/v1/course-reports/{$this->course->id}?store={$this->downtown}", $this->headers())->json('data.summary');
        $this->assertSame(3, $downtown['assigned']);
        $this->assertSame(2, $downtown['overdue']);
        $this->assertSame(1, $downtown['completed']);
    }

    public function test_the_summary_always_matches_the_rows(): void
    {
        $statuses = CourseEnrollmentStatus::cases();
        mt_srand(42);
        foreach (range(1, 60) as $id) {
            $status = $statuses[mt_rand(0, 3)];
            $due = now('UTC')->addDays(mt_rand(-10, 10))->toDateString();
            $this->row($id, "P{$id}", $status, $due, mt_rand(0, 1) ? $this->downtown : $this->uptown, [
                'quiz_score' => mt_rand(0, 1) ? mt_rand(0, 100) : null,
                'completed_at' => $status === CourseEnrollmentStatus::Completed ? now('UTC')->subDays(mt_rand(0, 15)) : null,
            ]);
        }

        $summary = $this->getJson("/api/v1/course-reports/{$this->course->id}", $this->headers())->json('data.summary');

        $active = CourseEnrollment::query()->where('status', '!=', 'cancelled')->get();
        $completed = $active->where('status', CourseEnrollmentStatus::Completed);
        $scores = $active->whereNotNull('quiz_score')->pluck('quiz_score');

        $this->assertSame($active->count(), $summary['assigned']);
        $this->assertSame($active->filter->isOverdue()->count(), $summary['overdue']);
        $this->assertSame($completed->count(), $summary['completed']);
        $this->assertSame(
            $completed->filter(fn ($e) => $e->completed_at->toDateString() <= $e->due_date->toDateString())->count(),
            $summary['completed_on_time'],
        );
        $this->assertEqualsWithDelta(round($scores->avg(), 2), $summary['average_quiz_score'], 0.01);

        // ...and the people table agrees with the summary, page by page.
        $table = $this->getJson("/api/v1/course-reports/{$this->course->id}?per_page=200", $this->headers())->json('data.people');
        $this->assertSame($summary['assigned'], $table['total']);
        $this->assertSame($summary['overdue'], collect($table['data'])->where('is_overdue', true)->count());
    }

    public function test_the_people_table_filters(): void
    {
        $this->seedKnownRows();
        $names = fn (string $query) => array_column(array_column(
            $this->getJson("/api/v1/course-reports/{$this->course->id}?{$query}", $this->headers())->assertOk()->json('data.people.data'),
            'user',
        ), 'name');

        $this->assertSame(['Amal 1', 'Basel 2'], $names('status=overdue'));
        $this->assertSame(['Dana 4', 'Eli 5'], $names('status=completed'));
        $this->assertSame(['Amal 1', 'Fadi 6'], $names('status=not_started'));
        $this->assertSame(['Carla 3', 'Eli 5', 'Fadi 6'], $names("store={$this->uptown}"));
        $this->assertSame(['Carla 3'], $names('search=carla'));
        $this->assertSame(['Eli 5'], $names('search=u5@'));
        $this->assertSame([], $names('search=gone'), 'cancelled people are not in the table');
    }

    public function test_the_people_table_sorts_and_pages(): void
    {
        $this->seedKnownRows();

        $sorted = $this->getJson("/api/v1/course-reports/{$this->course->id}?sort=progress&direction=desc", $this->headers())->json('data.people.data');
        $this->assertSame([100, 100, 80, 50, 0, 0], array_column($sorted, 'progress_percent'));

        $page = $this->getJson("/api/v1/course-reports/{$this->course->id}?per_page=4&page=2", $this->headers())->json('data.people');
        $this->assertSame(['current_page' => 2, 'per_page' => 4, 'total' => 6, 'last_page' => 2], array_diff_key($page, ['data' => 1]));
        $this->assertCount(2, $page['data']);
    }

    public function test_a_row_says_whether_it_was_completed_on_time(): void
    {
        $this->seedKnownRows();

        $rows = collect($this->getJson("/api/v1/course-reports/{$this->course->id}", $this->headers())->json('data.people.data'))
            ->keyBy(fn ($r) => $r['user']['name']);

        $this->assertTrue($rows['Dana 4']['completed_on_time']);
        $this->assertFalse($rows['Eli 5']['completed_on_time']);
        $this->assertNull($rows['Amal 1']['completed_on_time']);
        $this->assertTrue($rows['Amal 1']['is_overdue']);
    }

    public function test_bad_filters_are_refused_and_an_unknown_course_is_404(): void
    {
        $this->getJson("/api/v1/course-reports/{$this->course->id}?status=cancelled", $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->getJson("/api/v1/course-reports/{$this->course->id}?sort=password", $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('sort');
        $this->getJson('/api/v1/course-reports/999', $this->headers())->assertNotFound();
    }

    public function test_one_persons_detail_has_every_lesson_and_attempt_including_removed_ones(): void
    {
        $video = $this->addVideoLesson($this->course, durationSeconds: 200);
        $quiz = $this->addQuizLesson($this->course);
        $removed = $this->addVideoLesson($this->course, required: false);
        $untouchedRemoved = $this->addVideoLesson($this->course, required: false);
        $person = $this->makeUser(1, 'Amal');
        $enrollment = $this->enroll($person, $this->course, CourseEnrollmentStatus::InProgress);

        $this->progressFor($enrollment, $video, ['percent' => 95, 'watched_seconds' => 190, 'completed_at' => now()]);
        $this->progressFor($enrollment, $removed, ['percent' => 20, 'watched_seconds' => 12]);
        $qp = $this->progressFor($enrollment, $quiz, ['attempts_used' => 2, 'best_score' => 50, 'extra_attempts' => 1]);
        foreach ([[1, 0.0], [2, 50.0]] as [$no, $score]) {
            QuizAttempt::query()->create([
                'lesson_progress_id' => $qp->id, 'enrollment_id' => $enrollment->id, 'lesson_id' => $quiz->id,
                'user_id' => $person->id, 'attempt_no' => $no,
                'score' => $score, 'passed' => false, 'submitted_at' => now(),
            ]);
        }
        $removed->delete();
        $untouchedRemoved->delete();

        $data = $this->getJson("/api/v1/course-reports/{$this->course->id}/people/{$person->id}", $this->headers())->assertOk()->json('data');

        $this->assertSame('Amal 1', $data['enrollment']['user']['name']);
        $this->assertSame([$video->id, $quiz->id, $removed->id], array_column($data['lessons'], 'id'), 'a removed lesson with no progress is left out');
        $this->assertSame(95, $data['lessons'][0]['video']['percent']);
        $this->assertSame([0, 50], array_column($data['lessons'][1]['quiz']['attempts'], 'score'));
        $this->assertSame(1, $data['lessons'][1]['quiz']['extra_attempts']);
        $this->assertTrue($data['lessons'][2]['removed']);
    }

    public function test_a_cancelled_person_still_has_a_detail_but_a_never_assigned_one_is_404(): void
    {
        $person = $this->makeUser(1);
        $this->enroll($person, $this->course, CourseEnrollmentStatus::Cancelled);

        $this->getJson("/api/v1/course-reports/{$this->course->id}/people/{$person->id}", $this->headers())
            ->assertOk()->assertJsonPath('data.enrollment.status', 'cancelled');
        $this->getJson("/api/v1/course-reports/{$this->course->id}/people/{$this->makeUser(2)->id}", $this->headers())->assertNotFound();
    }

    public function test_a_persons_courses_list_every_assignment_ever(): void
    {
        $person = $this->makeUser(1, 'Amal');
        $other = $this->makeCourse(CourseStatus::Archived, ['title' => 'Old course']);
        $this->enroll($person, $this->course, CourseEnrollmentStatus::Completed);
        $this->enroll($person, $other, CourseEnrollmentStatus::Cancelled);

        $data = $this->getJson("/api/v1/course-people/{$person->id}", $this->headers())->assertOk()->json('data');

        $this->assertSame('Amal 1', $data['user']['name']);
        $this->assertEqualsCanonicalizing(['completed', 'cancelled'], array_column($data['courses'], 'status'));
        $this->getJson('/api/v1/course-people/999999', $this->headers())->assertNotFound();
    }

    public function test_the_export_is_the_filtered_table_as_xlsx(): void
    {
        $this->seedKnownRows();

        $response = $this->get("/api/v1/course-reports/{$this->course->id}/export?store={$this->downtown}&sort=name", $this->headers());
        $response->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
            ->assertDownload('course-'.$this->course->id.'-report-'.now('UTC')->format('Y-m-d').'.xlsx');

        $file = $response->baseResponse->getFile()->getPathname();
        $reader = new Reader;
        $reader->open($file);
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
        }
        $reader->close();

        $this->assertSame($this->course->title, $rows[0][0]);
        // (The reader skips the empty spacer row.)
        $heading = array_search('Name', array_column($rows, 0), true);
        $this->assertSame(['Name', 'Email', 'Store', 'Status', 'Overdue'], array_slice($rows[$heading], 0, 5));
        $people = array_slice($rows, $heading + 1);
        $this->assertSame(['Amal 1', 'Basel 2', 'Dana 4'], array_column($people, 0), 'same filter and order as the table');
        $this->assertSame(['Yes', 'Yes', ''], array_column($people, 4), 'overdue column');
        $this->assertSame([0, 50, 100], array_column($people, 6));
        $this->assertSame('Yes', $people[2][12], 'Dana completed on time');

        // The temporary file is removed once sent.
        ob_start();
        $response->baseResponse->sendContent();
        ob_end_clean();
        $this->assertFileDoesNotExist($file);
    }

    public function test_a_name_that_looks_like_a_formula_stays_text(): void
    {
        $this->row(1, '=HYPERLINK("http://evil")', CourseEnrollmentStatus::NotStarted, now('UTC')->addDay()->toDateString(), $this->downtown);

        $file = $this->get("/api/v1/course-reports/{$this->course->id}/export", $this->headers())->baseResponse->getFile()->getPathname();

        $zip = new \ZipArchive;
        $zip->open($file);
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        $this->assertStringNotContainsString('<f>', $sheet, 'no formula cells');
        $this->assertStringContainsString('=HYPERLINK(&quot;http://evil&quot;)', $sheet, 'written as plain text');
    }

    public function test_skip_attempts_show_per_video_per_person_and_in_the_export(): void
    {
        $a = $this->addVideoLesson($this->course);
        $b = $this->addVideoLesson($this->course);
        $cheat = $this->row(1, 'Cheater', CourseEnrollmentStatus::InProgress, now('UTC')->addDays(3)->toDateString(), $this->downtown);
        $this->progressFor($cheat, $a, ['skip_attempts' => 2, 'ignored_seconds' => 90]);
        $this->progressFor($cheat, $b, ['skip_attempts' => 1, 'ignored_seconds' => 15]);
        $this->row(2, 'Honest', CourseEnrollmentStatus::InProgress, now('UTC')->addDays(3)->toDateString(), $this->downtown);

        // The person detail: per video.
        $lessons = $this->getJson("/api/v1/course-reports/{$this->course->id}/people/1", $this->headers())->json('data.lessons');
        $this->assertSame([2, 1], array_column(array_column($lessons, 'video'), 'skip_attempts'));
        $this->assertSame([90, 15], array_column(array_column($lessons, 'video'), 'ignored_seconds'));

        // The people table: the person's totals.
        $rows = collect($this->getJson("/api/v1/course-reports/{$this->course->id}", $this->headers())->json('data.people.data'))
            ->keyBy(fn ($r) => $r['user']['name']);
        $this->assertSame([3, 105], [$rows['Cheater 1']['skip_attempts'], $rows['Cheater 1']['ignored_seconds']]);
        $this->assertSame([0, 0], [$rows['Honest 2']['skip_attempts'], $rows['Honest 2']['ignored_seconds']]);

        // The export: two more columns.
        $file = $this->get("/api/v1/course-reports/{$this->course->id}/export?sort=name", $this->headers())->baseResponse->getFile()->getPathname();
        $reader = new Reader;
        $reader->open($file);
        $all = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $all[] = $row->toArray();
            }
        }
        $reader->close();
        $heading = array_search('Name', array_column($all, 0), true);
        $this->assertSame(['Skip attempts', 'Seconds refused'], array_slice($all[$heading], 14, 2));
        $this->assertSame([3, 105], array_slice($all[$heading + 1], 14, 2), 'Cheater');
        $this->assertSame([0, 0], array_slice($all[$heading + 2], 14, 2), 'Honest');
    }

    public function test_the_export_runs_under_the_export_limit(): void
    {
        $this->assertContains('throttle:api-export', Route::getRoutes()->getByName('api.v1.course-reports.export')->gatherMiddleware());
    }
}
