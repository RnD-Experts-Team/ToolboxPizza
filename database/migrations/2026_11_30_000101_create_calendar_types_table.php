<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The calendar's "Type" list (Inspection, Delivery, …), kept by the super
 * admin (pizzasys: `administer calendar types`, held by no role).
 *
 * An event or task points at one (`calendar_type_id`, optional). A deleted
 * type is soft-deleted: gone from the list, still named on the events that
 * used it. Older events keep their free-text `category`, untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calendar_types', function (Blueprint $table) {
            $table->id();
            $table->string('name', 40);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::table('calendar_events', function (Blueprint $table) {
            $table->foreignId('calendar_type_id')->nullable()->after('category')->constrained('calendar_types');
        });
    }

    public function down(): void
    {
        Schema::table('calendar_events', function (Blueprint $table) {
            $table->dropConstrainedForeignId('calendar_type_id');
        });

        Schema::dropIfExists('calendar_types');
    }
};
