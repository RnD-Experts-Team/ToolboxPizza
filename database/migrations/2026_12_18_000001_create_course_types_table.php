<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The course "Type" list (Meeting, Training, …), kept by HQ (`manage courses`).
 *
 * A course points at one (`course_type_id`, optional). A deleted type is
 * soft-deleted: gone from the list, still named on the courses that used it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_types', function (Blueprint $table) {
            $table->id();
            $table->string('name', 40);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::table('courses', function (Blueprint $table) {
            $table->foreignId('course_type_id')->nullable()->after('description')->constrained('course_types');
        });
    }

    public function down(): void
    {
        Schema::table('courses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('course_type_id');
        });

        Schema::dropIfExists('course_types');
    }
};
