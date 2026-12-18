<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per person per lesson, video or quiz. Created on the first progress
 * report or first quiz attempt.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lesson_progress', function (Blueprint $table) {
            $table->id();

            // Cascade: an enrollment is only ever deleted while not_started,
            // i.e. before any progress exists - this is a safety net.
            $table->foreignId('enrollment_id')->constrained('course_enrollments')->cascadeOnDelete();

            // Restrict: lessons soft-delete, so this never fires.
            $table->foreignId('lesson_id')->constrained('course_lessons')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();

            // ── Video ────────────────────────────────────────────────────────
            // Seeking ahead is never credited and playback is 1x, so what was
            // watched is everything up to the furthest point: watched_seconds
            // equals max_position. No list of watched parts is kept.
            $table->unsignedInteger('watched_seconds')->default(0);
            $table->unsignedInteger('max_position')->default(0);  // furthest point reached
            $table->unsignedInteger('last_position')->default(0); // resume point
            $table->unsignedTinyInteger('percent')->default(0);

            // SERVER time of the last accepted report: the 1x-speed wall-clock check.
            $table->dateTime('last_progress_at')->nullable();

            // Cheat attempts the server refused - kept so the report can show
            // who tried: reports with a jump ahead or a speed-up, and the
            // seconds refused.
            $table->unsignedInteger('skip_attempts')->default(0);
            $table->unsignedInteger('ignored_seconds')->default(0);

            // ── Quiz ─────────────────────────────────────────────────────────
            $table->unsignedTinyInteger('attempts_used')->default(0);
            $table->unsignedTinyInteger('extra_attempts')->default(0); // granted by an admin
            $table->decimal('best_score', 5, 2)->nullable();

            // Set once - never set back to null, so completion never reverts.
            $table->dateTime('completed_at')->nullable();

            $table->timestamps();

            $table->unique(['enrollment_id', 'lesson_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lesson_progress');
    }
};
