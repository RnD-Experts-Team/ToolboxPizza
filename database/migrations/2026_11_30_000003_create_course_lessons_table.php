<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A video or a quiz inside a course. Soft-deleted so the progress and quiz
 * attempts people already made still point at something readable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_lessons', function (Blueprint $table) {
            $table->id();

            // Restrict: courses are archived, never deleted.
            $table->foreignId('course_id')->constrained('courses')->restrictOnDelete();

            $table->string('type', 10); // video | quiz
            $table->string('title', 200);

            // Display AND unlock order. Kept gap-free by CourseService.
            $table->unsignedSmallInteger('position');

            // An optional lesson never locks the ones after it.
            $table->boolean('is_required')->default(true);

            // Video lessons only. Null on delete so a pruned video never takes
            // the lesson row (and the history pointing at it) with it.
            $table->foreignId('video_id')->nullable()->constrained('course_videos')->nullOnDelete();

            // Quiz lessons only (CourseService fills the defaults 80 / 3).
            $table->unsignedTinyInteger('pass_percent')->nullable();
            $table->unsignedTinyInteger('max_attempts')->nullable();

            $table->timestamps();
            $table->softDeletes();

            // A course's live lessons in order - the query behind every screen.
            $table->index(['course_id', 'deleted_at', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('course_lessons');
    }
};
