<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Incentives: one disputed line of a dispute. `snapshot` is copied from the
 * published card on the server, never from the request:
 *   a metric:  {goal, actual, points, max, lost}
 *   `closing`: {online, store, lost}   (lost = the closing penalty)
 *
 * The decision columns are Data's latest decision on the line
 * (`data.v1.incentive.dispute.decided`); a later decision replaces an earlier
 * one. category null with a decided_at = rejected.
 *
 * A metric can be disputed once per store and week ACROSS disputes; that spans
 * two tables, so IncentiveDisputeService enforces it (under a lock on the
 * published week). This unique index covers the single-dispute case.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inc_dispute_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dispute_id')->constrained('inc_disputes')->cascadeOnDelete();
            $table->string('metric', 64);
            $table->json('snapshot');
            $table->string('category', 64)->nullable();
            $table->decimal('percent', 6, 2)->nullable();
            $table->decimal('points_returned', 8, 2)->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->unique(['dispute_id', 'metric']);
            $table->index('metric');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inc_dispute_items');
    }
};
