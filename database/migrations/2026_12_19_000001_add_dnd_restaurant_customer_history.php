<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. Customers keep a history of their visits, ratings, tips and dismissals, portions note when
     * their customer was dismissed, and the restaurant gets a reputation
     */
    public function up(): void
    {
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

        Schema::table('dnd__restaurant_restaurant', function (Blueprint $table) {
            // From 1 to 5, which moves a little with every rating. New restaurants start in the middle
            $table->decimal('reputation', 4, 2)->default(3.0);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('dnd__restaurant_restaurant', function (Blueprint $table) {
            $table->dropColumn('reputation');
        });

        Schema::table('dnd__restaurant_order_item', function (Blueprint $table) {
            $table->dropColumn('dismissed');
        });

        Schema::table('dnd__restaurant_customer', function (Blueprint $table) {
            $table->dropColumn(['visits', 'ratings', 'satisfaction_total', 'tips_total', 'dismissals']);
        });
    }
};
