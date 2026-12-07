<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A course: an ordered list of video and quiz lessons that HQ assigns with a
 * due date. Never deleted - archived - because enrollments and the reports
 * built on them point at it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('courses', function (Blueprint $table) {
            $table->id();
            $table->string('title', 200);
            $table->text('description')->nullable();

            // On the public disk: a cover is not sensitive, and a public URL
            // lets <img> load it without a bearer token. Videos are private.
            $table->string('cover_path')->nullable();

            // draft | published | archived - CourseStatus owns the legal moves.
            // No published_at / archived_at: nothing reads them (schema review).
            $table->string('status', 20)->default('draft');

            $table->foreignId('created_by')->constrained('users');
            $table->timestamps();

            // The admin list: filtered by status, newest change first.
            $table->index(['status', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('courses');
    }
};
