<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every submitted quiz attempt, with the answers and the points each question
 * earned - what the per-person report shows. Written once, never updated.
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
            $table->json('answers'); // {question_id: [option_id, ...]}
            $table->json('points');  // {question_id: earned}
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
