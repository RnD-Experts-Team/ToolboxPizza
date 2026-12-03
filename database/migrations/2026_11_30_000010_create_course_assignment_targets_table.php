<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What an admin picked in one assignment, one row per pick - instead of JSON
 * lists on course_assignments:
 *
 *   kind = user   value = a user id         (people picked one by one)
 *   kind = store  value = a store code      (whole stores, or the stores of a role pick)
 *   kind = role   value = a role name
 *
 * The history shown on the course reads these back. With rows, "which
 * assignments included Downtown?" is a plain WHERE kind/value.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_assignment_targets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assignment_id')->constrained('course_assignments')->cascadeOnDelete();
            $table->string('kind', 10); // user | store | role
            $table->string('value', 100);

            $table->index('assignment_id');
            $table->index(['kind', 'value']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('course_assignment_targets');
    }
};
