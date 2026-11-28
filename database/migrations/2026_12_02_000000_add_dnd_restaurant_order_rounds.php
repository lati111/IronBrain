<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. A table that orders again adds a round to its order instead of placing a new one, so orders
     * keep the round they are on and when the rounds before it were ordered, and entries the round they belong to
     */
    public function up(): void
    {
        Schema::table('dnd__restaurant_order', function (Blueprint $table) {
            $table->unsignedInteger('round')->default(1)->after('status');
            // When each round before the current one was ordered and how long it could take, by round
            $table->json('rounds')->nullable()->after('round');
        });

        Schema::table('dnd__restaurant_order_item', function (Blueprint $table) {
            $table->unsignedInteger('round')->default(1)->after('order_uuid');
        });
    }

    /**
     * Reverse the migrations
     */
    public function down(): void
    {
        Schema::table('dnd__restaurant_order_item', function (Blueprint $table) {
            $table->dropColumn('round');
        });

        Schema::table('dnd__restaurant_order', function (Blueprint $table) {
            $table->dropColumn(['round', 'rounds']);
        });
    }
};
