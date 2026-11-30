<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The heart of the module: one summary row per person per course.
 *
 * Reports read ONLY this table. It is kept current at write time - when a
 * lesson completes or a quiz attempt is submitted, EnrollmentProgressService
 * recalculates the row - so a report is a GROUP BY over an index, never a scan
 * of lesson_progress.
 *
 * `overdue` is deliberately not a status: it is `due_date < today` on an open
 * row, computed at read time, so no job has to flip it at midnight.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_enrollments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_id')->constrained('courses')->restrictOnDelete();

            // Restrict is inert in practice: UserDeletedHandler keeps the local
            // user row (same reasoning as tickets.reported_by).
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();

            // The assignment that created or last reactivated this row.
            $table->foreignId('assignment_id')->constrained('course_assignments')->restrictOnDelete();

            // The store the person was reached through, frozen at assignment time
            // so the report says who was assigned from where. Null when a person
            // picked directly holds no single store.
            $table->string('store_code', 20)->nullable();

            $table->date('due_date');

            // not_started | in_progress | completed | cancelled
            $table->string('status', 20)->default('not_started');

            // The summary the report reads. Recalculated, never hand-edited.
            $table->unsignedSmallInteger('required_total')->default(0);
            $table->unsignedSmallInteger('required_done')->default(0);
            $table->unsignedTinyInteger('progress_percent')->default(0);
            $table->decimal('quiz_score', 5, 2)->nullable(); // avg of best score per quiz tried

            $table->dateTime('started_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->dateTime('last_activity_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();

            // Each reminder kind goes out once; changing due_date clears both.
            $table->dateTime('reminded_soon_at')->nullable();
            $table->dateTime('reminded_overdue_at')->nullable();

            $table->timestamps();

            // Never two rows for one person in one course - re-assigning reuses it.
            $table->unique(['course_id', 'user_id']);

            // Report summary + people table (+ store filter), and the per-course
            // counts on the course list. due_date is LAST so the counts' overdue
            // column is answered from the index alone (covering): measured on
            // MySQL 8 with 120k rows, a page of 20 courses went 100 ms → 21 ms.
            $table->index(['course_id', 'status', 'store_code', 'due_date']);
            // "My courses".
            $table->index(['user_id', 'status']);
            // Reminders and overdue.
            $table->index(['status', 'due_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('course_enrollments');
    }
};
