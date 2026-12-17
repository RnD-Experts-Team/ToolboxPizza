<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Incentives: the weekly scorecards the Data service has PUBLISHED, a copy
 * written by `data.v1.incentive.week.published`. The dispute form is built
 * from these and a dispute's snapshot is copied from them.
 *
 * Only the latest version per (week_start, store_id) is kept: Data re-sends a
 * card with a higher version when the specialist edits it after publishing,
 * and an older (redelivered) one never overwrites a newer one.
 *
 * store_id is the Data store id, i.e. the store code ("03795-00001"; the demo
 * stores are "99001".."99004") - the same string as {storeId} in the routes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inc_published_weeks', function (Blueprint $table) {
            $table->id();
            $table->date('week_start'); // a Tuesday; the week is Tuesday..Monday
            $table->string('store_id', 32);
            $table->unsignedInteger('version');
            $table->decimal('score', 8, 2)->nullable();
            $table->string('label', 64)->nullable();
            $table->json('lines');   // [{metric, label, goal, actual, points, max, lost}, ...]
            $table->json('closing'); // {online, store, penalty}
            $table->timestamps();

            $table->unique(['week_start', 'store_id']);
            $table->index(['store_id', 'week_start']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inc_published_weeks');
    }
};
