<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Incentives: the people list, a COPY of the Data service's (LC_PIZZA_DATA).
 *
 * Data owns it and sends every change as `data.v1.incentive.person.upserted`;
 * this table is only ever written by IncentivePersonUpsertedHandler (and the
 * local `incentives:demo-person` helper). user_id is the pizzasys user id, the
 * same id the caller's token resolves to.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inc_people', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->unique();
            $table->string('name');
            // Store Manager | Doubler | Senior
            $table->string('position', 32);
            // 2 or 3; null when Data does not say.
            $table->unsignedTinyInteger('shift')->nullable();
            $table->date('start_date')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->index(['active', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inc_people');
    }
};
