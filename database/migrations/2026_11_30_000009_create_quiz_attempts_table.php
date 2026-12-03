<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every submitted quiz attempt: its number, score and result. What was picked,
 * and the points each question earned, are in quiz_attempt_answers. Written
 * once, never updated.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quiz_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lesson_progress_id')->constrained('lesson_progress')->cascadeOnDelete();

            // Denormalised for the reports and for the QUIZ_LOCKED check
            // ("has anyone attempted this lesson?") without a join.
            $table->foreignId('enrollment_id')->constrained('course_enrollments')->cascadeOnDelete();
            $table->foreignId('lesson_id')->constrained('course_lessons')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();

            $table->unsignedTinyInteger('attempt_no');
            // The options picked and the points per question are rows in
            // quiz_attempt_answers - no JSON.
            $table->decimal('score', 5, 2);
            $table->boolean('passed');
            $table->dateTime('submitted_at');
            $table->dateTime('created_at')->nullable();

            // A double-submitted attempt hits this instead of counting twice.
            $table->unique(['lesson_progress_id', 'attempt_no']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quiz_attempts');
    }
};
