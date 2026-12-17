<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Incentives: "I went to <absent>'s store and covered for them on <date>",
 * recorded by the person who covered. This service OWNS these rows; Data gets
 * each one as `toolbox.v1.incentive.coverage.recorded` / `.deleted`.
 *
 * Deleting is soft (deleted_at + why + who), so the specialist still sees the
 * mistake and Data can be told to undo it.
 *
 * (date, absent_user_id, covered_by_user_id) is unique among NON-deleted rows
 * only - a deleted mistake must not block recording it again. A plain unique
 * index cannot say that portably (MySQL has no partial indexes, and NULL
 * deleted_at never collides), so the rule is enforced by
 * IncentiveCoverageService inside a transaction; this index only serves it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inc_coverages', function (Blueprint $table) {
            $table->id();
            $table->date('date');
            $table->unsignedBigInteger('absent_user_id');
            $table->unsignedBigInteger('covered_by_user_id');
            $table->text('note')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->string('deleted_reason', 500)->nullable();
            $table->unsignedBigInteger('deleted_by_user_id')->nullable();

            $table->index(['date', 'absent_user_id', 'covered_by_user_id'], 'inc_coverages_date_absent_coverer_index');
            $table->index(['covered_by_user_id', 'date']);
            $table->index(['absent_user_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inc_coverages');
    }
};
