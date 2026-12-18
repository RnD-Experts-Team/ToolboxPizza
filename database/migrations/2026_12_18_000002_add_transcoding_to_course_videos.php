<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lower qualities (720p / 480p / 360p) made by the transcoding server - the
 * same one the old courses system used. The original file always stays and
 * always plays; the qualities are extra choices for a slow connection.
 *
 *  transcode_token        what the server knows the video by (its `video_id`)
 *  transcode_secret_hash  sha256 of the secret inside our callback URL
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('course_videos', function (Blueprint $table) {
            $table->string('transcode_status', 20)->default('none')->after('height');
            $table->uuid('transcode_token')->nullable()->unique()->after('transcode_status');
            $table->string('transcode_secret_hash', 64)->nullable()->unique()->after('transcode_token');
            $table->timestamp('transcode_requested_at')->nullable()->after('transcode_secret_hash');
            $table->timestamp('transcode_finished_at')->nullable()->after('transcode_requested_at');
            $table->string('transcode_error', 500)->nullable()->after('transcode_finished_at');

            $table->index(['transcode_status', 'transcode_requested_at']);
        });

        Schema::create('course_video_qualities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_video_id')->constrained('course_videos')->cascadeOnDelete();
            $table->string('quality', 10);
            $table->string('path');
            $table->unsignedBigInteger('size_bytes');
            $table->timestamps();

            $table->unique(['course_video_id', 'quality']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('course_video_qualities');

        Schema::table('course_videos', function (Blueprint $table) {
            $table->dropIndex(['transcode_status', 'transcode_requested_at']);
            $table->dropUnique(['transcode_token']);
            $table->dropUnique(['transcode_secret_hash']);
            $table->dropColumn([
                'transcode_status', 'transcode_token', 'transcode_secret_hash',
                'transcode_requested_at', 'transcode_finished_at', 'transcode_error',
            ]);
        });
    }
};
