<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Public courses: a course anyone signed in can start from the course library,
 * besides being assigned with a due date.
 *
 *  courses.is_public          shown in the library (default: no - every
 *                             existing course stays exactly as it is)
 *  courses.public_in_order    lessons unlock in order for people who started
 *                             it themselves (default: yes, like assigned)
 *
 *  course_enrollments.source  assigned | self. Every existing row is assigned.
 *  course_enrollments.assignment_id / due_date
 *                             NULL for a self-started enrollment: nobody
 *                             assigned it and nothing is due.
 *
 * Adds and relaxes only: nothing is dropped, no existing value changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('courses', function (Blueprint $table) {
            $table->boolean('is_public')->default(false)->after('status');
            $table->boolean('public_in_order')->default(true)->after('is_public');
            // The library: published + public.
            $table->index(['is_public', 'status']);
        });

        Schema::table('course_enrollments', function (Blueprint $table) {
            $table->string('source', 10)->default('assigned')->after('assignment_id');
            $table->unsignedBigInteger('assignment_id')->nullable()->change();
            $table->date('due_date')->nullable()->change();
            // Reports read one source at a time.
            $table->index(['course_id', 'source', 'status']);
        });
    }

    public function down(): void
    {
        // A self-started enrollment has no assignment or due date to go back
        // to NOT NULL with, and it did not exist before: it goes.
        DB::table('course_enrollments')->where('source', 'self')->delete();

        Schema::table('course_enrollments', function (Blueprint $table) {
            $table->dropIndex(['course_id', 'source', 'status']);
            $table->dropColumn('source');
        });
        Schema::table('course_enrollments', function (Blueprint $table) {
            $table->unsignedBigInteger('assignment_id')->nullable(false)->change();
            $table->date('due_date')->nullable(false)->change();
        });

        Schema::table('courses', function (Blueprint $table) {
            $table->dropIndex(['is_public', 'status']);
            $table->dropColumn(['is_public', 'public_in_order']);
        });
    }
};
