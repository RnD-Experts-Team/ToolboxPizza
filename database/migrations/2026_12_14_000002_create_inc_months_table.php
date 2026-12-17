<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Incentives: the KPI months, a COPY of the Data service's
 * (`data.v1.incentive.month.updated`).
 *
 * `weeks` is the list of week-start dates ('Y-m-d', each a Tuesday) that make
 * up the month; a week is Tuesday..Monday. A coverage can only be recorded or
 * deleted on a date inside a week of an `open` month.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inc_months', function (Blueprint $table) {
            $table->id();
            $table->string('month', 7)->unique(); // 'Y-m'
            $table->string('status', 16)->default('open'); // open | locked | finalized
            $table->json('weeks');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inc_months');
    }
};
