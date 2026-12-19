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
     * for speed. Customers keep a history of their visits, ratings, tips and dismissals, portions note when their
     * customer was dismissed, and the restaurant gets a reputation. Restaurants can set up supply orders, which pay for
     * a set of ingredients and have them delivered to the pile on the same date every month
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
            // From 1 to 5, which moves a little with every rating. New restaurants start in the middle
            $table->decimal('reputation', 4, 2)->default(3.0);
        });

        Schema::table('dnd__restaurant_customer', function (Blueprint $table) {
            $table->unsignedInteger('visits')->default(0);
            // How many portions were rated, and the sum of what they were rated, to work out the average from
            $table->unsignedInteger('ratings')->default(0);
            $table->decimal('satisfaction_total', 10, 2)->default(0);
            $table->decimal('tips_total', 10, 2)->default(0);
            $table->unsignedInteger('dismissals')->default(0);
        });

        Schema::table('dnd__restaurant_order_item', function (Blueprint $table) {
            // Whether the customer was sent away by the players before the order was done
            $table->boolean('dismissed')->default(false);
        });

        Schema::create('dnd__restaurant_supply_order', function (Blueprint $table) {
            $table->uuid('uuid')->primary();
            $table->foreignUuid('restaurant_uuid');
            $table->string('name', 255);
            // The day of the month it is delivered on. Months that are shorter get it on their last day
            $table->unsignedTinyInteger('day');
            // In bits
            $table->unsignedInteger('cost');
            // What is delivered, as ingredient_uuid and amount
            $table->json('items');
            // The restaurant's date it was last delivered on, or when it was set up
            $table->date('last_delivered_on');
            $table->timestamps();

            $table->foreign('restaurant_uuid')->references('uuid')->on('dnd__restaurant_restaurant')->onDelete('cascade')->onUpdate('no action');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('dnd__restaurant_supply_order');

        Schema::table('dnd__restaurant_order_item', function (Blueprint $table) {
            $table->dropColumn('dismissed');
        });

        Schema::table('dnd__restaurant_customer', function (Blueprint $table) {
            $table->dropColumn(['visits', 'ratings', 'satisfaction_total', 'tips_total', 'dismissals']);
        });

        Schema::table('dnd__restaurant_restaurant', function (Blueprint $table) {
            $table->dropColumn(['swift_plating', 'reputation']);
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
