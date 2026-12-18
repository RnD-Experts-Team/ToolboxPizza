<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One assembled MP4. The row is written in the same transaction as the lesson
 * that uses it (POST courses/{id}/lessons with an upload_id), like ScreensPizza's
 * StationMedia on `complete`. Uploading chunks writes nothing here.
 *
 * The disk is not stored: it is config('toolbox.courses.video_disk'), which is
 * the PRIVATE local disk - videos play only through a signed URL.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_videos', function (Blueprint $table) {
            $table->id();
            $table->string('path');
            $table->string('file_name');

            // Sniffed from the bytes with finfo, never taken from the browser.
            $table->string('mime_type', 100);

            // After assembly, and verified equal to the total_size the browser declared.
            $table->unsignedBigInteger('size_bytes');

            // Read by the admin's browser (no ffprobe on the server).
            $table->unsignedInteger('duration_seconds');
            $table->unsignedSmallInteger('width')->nullable();
            $table->unsignedSmallInteger('height')->nullable();

            $table->timestamps();

            // courses:prune-uploads: old videos no lesson points at any more.
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('course_videos');
    }
};
