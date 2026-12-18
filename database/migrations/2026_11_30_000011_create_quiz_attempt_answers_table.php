<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What one quiz attempt answered, one row per option picked - instead of JSON
 * on quiz_attempts.
 *
 *  - a question answered with two options → two rows;
 *  - a question left unanswered          → one row, option_id NULL;
 *  - `points` (what the question earned) sits on the question's FIRST row only,
 *    NULL on the others, so SUM(points) per attempt is the attempt's total.
 *
 * With rows, "which question do most people get wrong?" is a GROUP BY
 * question_id, and the database guarantees every answer points at a real
 * question and option.
 *
 * Questions and options are restricted, not cascaded: they can only change
 * before the first attempt (QUIZ_LOCKED), so a row here never loses them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quiz_attempt_answers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('attempt_id')->constrained('quiz_attempts')->cascadeOnDelete();
            $table->foreignId('question_id')->constrained('quiz_questions')->restrictOnDelete();
            $table->foreignId('option_id')->nullable()->constrained('quiz_options')->restrictOnDelete();
            $table->decimal('points', 5, 2)->nullable();

            $table->index('attempt_id');
            $table->index(['question_id', 'option_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quiz_attempt_answers');
    }
};
