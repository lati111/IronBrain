<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. Recipes get the time it takes to eat a portion of them, and customers the speed they eat at.
     * Order entries keep how much of their portion has been eaten, as customers eat served portions by themselves.
     * Orders keep when everything was eaten, after which the waiter clears the plates away, which waiter jobs are
     * marked for. Recipes so far take 10 minutes to eat, and customers eat at normal speed
     */
    public function up(): void
    {
        Schema::table('dnd__restaurant_recipe', function (Blueprint $table) {
            // In minutes, at normal eating speed
            $table->unsignedInteger('consume_time')->default(10)->after('cooking_time');
        });

        Schema::table('dnd__restaurant_customer', function (Blueprint $table) {
            // How many minutes of a portion's consume time they get through in a minute
            $table->decimal('eating_speed', 5, 2)->default(1)->after('tip_cap');
        });

        Schema::table('dnd__restaurant_order_item', function (Blueprint $table) {
            // In minutes of consume time, so a portion is eaten once it reaches the recipe's
            $table->decimal('consume_progress', 8, 2)->default(0)->after('consumed_at');
        });

        Schema::table('dnd__restaurant_order', function (Blueprint $table) {
            // In the restaurant's time, once every entry was eaten
            $table->dateTime('eaten_at')->nullable()->after('fulfilled_at');
        });

        Schema::table('dnd__restaurant_work', function (Blueprint $table) {
            // Whether a waiter's trip takes eaten plates back to the kitchen, instead of bringing them to the table
            $table->boolean('clearing')->default(false)->after('carrier_uuid');
        });
    }

    /**
     * Reverse the migrations
     */
    public function down(): void
    {
        Schema::table('dnd__restaurant_recipe', function (Blueprint $table) {
            $table->dropColumn('consume_time');
        });

        Schema::table('dnd__restaurant_customer', function (Blueprint $table) {
            $table->dropColumn('eating_speed');
        });

        Schema::table('dnd__restaurant_order_item', function (Blueprint $table) {
            $table->dropColumn('consume_progress');
        });

        Schema::table('dnd__restaurant_order', function (Blueprint $table) {
            $table->dropColumn('eaten_at');
        });

        Schema::table('dnd__restaurant_work', function (Blueprint $table) {
            $table->dropColumn('clearing');
        });
    }
};
