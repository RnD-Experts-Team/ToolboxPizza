<?php

namespace Tests\Feature\Migrations;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The public-courses migration on existing data: every course stays private,
 * every enrollment stays assigned with its due date, and down() works.
 */
class PublicCoursesMigrationTest extends TestCase
{
    use DatabaseMigrations;

    public function test_existing_rows_keep_their_meaning_and_it_rolls_back(): void
    {
        /** @var Migration $migration */
        $migration = require database_path('migrations/2026_12_25_000001_add_public_courses.php');
        $migration->down();

        DB::table('users')->insert(['id' => 1, 'name' => 'A', 'email' => 'a@x']);
        $courseId = DB::table('courses')->insertGetId(['title' => 'C', 'status' => 'published', 'created_by' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $assignmentId = DB::table('course_assignments')->insertGetId(['course_id' => $courseId, 'audience' => 'people', 'assigned_by' => 1, 'due_date' => '2027-01-01', 'created_at' => now()]);
        DB::table('course_enrollments')->insert(['id' => 7, 'course_id' => $courseId, 'assignment_id' => $assignmentId, 'user_id' => 1, 'due_date' => '2027-01-01', 'status' => 'in_progress', 'created_at' => now(), 'updated_at' => now()]);

        $migration->up();

        $course = DB::table('courses')->find($courseId);
        $this->assertSame(0, (int) $course->is_public);
        $this->assertSame(1, (int) $course->public_in_order);
        $e = DB::table('course_enrollments')->find(7);
        $this->assertSame('assigned', $e->source);
        $this->assertSame($assignmentId, (int) $e->assignment_id);
        $this->assertStringStartsWith('2027-01-01', (string) $e->due_date);

        // A self-started row is possible now...
        DB::table('users')->insert(['id' => 2, 'name' => 'B', 'email' => 'b@x']);
        DB::table('course_enrollments')->insert(['id' => 8, 'course_id' => $courseId, 'user_id' => 2, 'source' => 'self', 'status' => 'not_started', 'created_at' => now(), 'updated_at' => now()]);

        // ...and down() removes only it, leaving the assigned row as it was.
        $migration->down();
        $this->assertFalse(Schema::hasColumn('course_enrollments', 'source'));
        $this->assertFalse(Schema::hasColumn('courses', 'is_public'));
        $this->assertSame([7], DB::table('course_enrollments')->pluck('id')->map(fn ($id) => (int) $id)->all());

        $migration->up();
    }
}
