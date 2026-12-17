<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Incentives: a store manager's dispute of points lost on a published week.
 * This service OWNS these rows; the Data service gets each one as
 * `toolbox.v1.incentive.dispute.submitted` and keys its copy on this id
 * (disputes.toolbox_dispute_id), then sends the decisions back as
 * `data.v1.incentive.dispute.decided`.
 *
 * AUTO_INCREMENT starts at 10000 on MySQL: Data's demo and test fixtures
 * already use Toolbox ids 5001-5003, 6001+ and 7001+, and a real dispute must
 * never land on one of those. (SQLite ignores the starting value.)
 *
 * status: submitted | under_review | decided - set by Data's decisions.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inc_disputes', function (Blueprint $table) {
            $table->id()->startingValue(10000);
            $table->string('store_id', 32);
            $table->date('week_start');
            $table->text('explanation');
            $table->string('status', 16)->default('submitted');
            $table->unsignedBigInteger('submitted_by');
            $table->timestamp('submitted_at');
            $table->timestamps();

            $table->index(['store_id', 'week_start']);
            $table->index('submitted_by');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inc_disputes');
    }
};
