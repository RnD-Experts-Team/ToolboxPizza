<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A quiz lesson's questions. Replaced as a whole list, and only until the first
 * attempt (QUIZ_LOCKED after that), so no timestamps are kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quiz_questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lesson_id')->constrained('course_lessons')->cascadeOnDelete();
            $table->string('type', 10); // single | multiple
            $table->text('text');
            $table->unsignedSmallInteger('points')->default(1);
            $table->unsignedSmallInteger('position');

            $table->index(['lesson_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quiz_questions');
    }
};
