<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. Recipes keep how long a meal stays hot or cold in the column that used to be fresh for, and
     * how long it is servable for in the column that used to be good for. Fresh for becomes a new column that only
     * says how long a meal is fresh. Meals and plates note when they finished and cooled, as their timers run from there
     */
    public function up(): void
    {
        Schema::table('dnd__restaurant_recipe', function (Blueprint $table) {
            $table->renameColumn('fresh_for', 'temperature_for');
            $table->renameColumn('good_for', 'servable_for');
        });

        Schema::table('dnd__restaurant_recipe', function (Blueprint $table) {
            // In minutes
            $table->integer('fresh_for')->default(30)->after('consume_time');
            $table->integer('fresh_bonus')->default(2)->after('fresh_for');
            // Hot or cold, or null for a meal that is served at any temperature
            $table->string('temperature')->nullable()->after('fresh_bonus');
            // How many minutes on a cooker it takes to get from lukewarm back to hot or cold
            $table->integer('temperature_time')->default(0)->after('temperature_for');
            // The quality lost by reheating a meal that had gone fully lukewarm, less for one that was still warm
            $table->integer('reheat_penalty')->default(0)->after('temperature_time');
        });

        Schema::table('dnd__restaurant_meal', function (Blueprint $table) {
            $table->dateTime('finished_at')->nullable()->after('cooking_ends_at');
            // When the meal left the cooker, null while it is in one
            $table->dateTime('cooled_at')->nullable()->after('finished_at');
            // The minutes of cooking a reheat needs, null for the first time it cooks
            $table->float('reheat_minutes')->nullable()->after('cooled_at');
            // The true quality lost to being reheated, added up
            $table->float('reheat_loss')->default(0)->after('reheat_minutes');
        });

        Schema::table('dnd__restaurant_served_meal', function (Blueprint $table) {
            $table->dateTime('finished_at')->nullable()->after('expires_at');
            $table->dateTime('cooled_at')->nullable()->after('finished_at');
            $table->integer('fresh_for_bonus')->default(0)->after('cooled_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('dnd__restaurant_served_meal', function (Blueprint $table) {
            $table->dropColumn(['finished_at', 'cooled_at', 'fresh_for_bonus']);
        });

        Schema::table('dnd__restaurant_meal', function (Blueprint $table) {
            $table->dropColumn(['finished_at', 'cooled_at', 'reheat_minutes', 'reheat_loss']);
        });

        Schema::table('dnd__restaurant_recipe', function (Blueprint $table) {
            $table->dropColumn(['fresh_for', 'fresh_bonus', 'temperature', 'temperature_time', 'reheat_penalty']);
        });

        Schema::table('dnd__restaurant_recipe', function (Blueprint $table) {
            $table->renameColumn('temperature_for', 'fresh_for');
            $table->renameColumn('servable_for', 'good_for');
        });
    }
};
