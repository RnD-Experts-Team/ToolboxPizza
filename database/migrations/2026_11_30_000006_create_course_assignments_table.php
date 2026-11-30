<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One "Assign" click, exactly as the admin made it - the history shown on the
 * course. The people it reached are the enrollments; this row only records the
 * choice and the counts. Written once, never updated.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_id')->constrained('courses')->restrictOnDelete();

            $table->string('audience', 20); // people | stores | store_roles

            // What was picked, as picked. Only the one(s) the audience uses are set.
            $table->json('user_ids')->nullable();
            $table->json('stores')->nullable(); // store codes
            $table->json('roles')->nullable();  // role names

            $table->date('due_date');

            $table->unsignedInteger('created_count')->default(0);     // new enrollments
            $table->unsignedInteger('skipped_count')->default(0);     // already active / completed
            $table->unsignedInteger('reactivated_count')->default(0); // were cancelled

            $table->foreignId('assigned_by')->constrained('users');
            $table->dateTime('created_at')->nullable();

            $table->index(['course_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('course_assignments');
    }
};
