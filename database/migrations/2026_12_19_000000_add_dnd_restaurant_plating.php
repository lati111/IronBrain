<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. Employees get a plating skill and keep what they are holding while plating, recipes get a
     * plating speed, and plated portions note when they were done plating, which for the portions that were plated
     * already is when they were made. The restaurant can plate in swift mode, which trades the quality bonus of plating
     * for speed
     */
    public function up(): void
    {
        Schema::table('dnd__restaurant_employee', function (Blueprint $table) {
            // How aesthetically pleasing the employee plates a meal, which is also how many times faster in swift mode
            $table->decimal('plating_skill', 8, 2)->default(1.0)->after('cleaning_skill');
            // The recipe the employee is plating and the serving tools they are holding for it, as equipment_uuid and amount
            $table->json('plating_hold')->nullable();
        });

        Schema::table('dnd__restaurant_recipe', function (Blueprint $table) {
            // How many minutes it takes to plate a portion
            $table->decimal('plating_speed', 8, 2)->default(0.5)->after('consume_time');
        });

        Schema::table('dnd__restaurant_served_meal', function (Blueprint $table) {
            // Null while the portion is still being plated
            $table->dateTime('plated_at')->nullable();
            // The serving tools the portion needs to be plated with, as equipment_uuid and amount
            $table->json('tools')->nullable();
        });
        DB::table('dnd__restaurant_served_meal')->update(['plated_at' => DB::raw('created_at')]);

        Schema::table('dnd__restaurant_restaurant', function (Blueprint $table) {
            $table->boolean('swift_plating')->default(false);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('dnd__restaurant_restaurant', function (Blueprint $table) {
            $table->dropColumn('swift_plating');
        });

        Schema::table('dnd__restaurant_served_meal', function (Blueprint $table) {
            $table->dropColumn(['plated_at', 'tools']);
        });

        Schema::table('dnd__restaurant_recipe', function (Blueprint $table) {
            $table->dropColumn('plating_speed');
        });

        Schema::table('dnd__restaurant_employee', function (Blueprint $table) {
            $table->dropColumn(['plating_skill', 'plating_hold']);
        });
    }
};
