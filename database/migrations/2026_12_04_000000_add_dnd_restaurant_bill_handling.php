<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. A waiter takes the bill of a table that asked for it, after which it waits to be settled
     */
    public function up(): void
    {
        Schema::table('dnd__restaurant_work', function (Blueprint $table) {
            // Whether the waiter is taking the bill of the order, instead of taking the order itself
            $table->boolean('billing')->default(false)->after('clearing');
        });

        Schema::table('dnd__restaurant_order', function (Blueprint $table) {
            // When the waiter arrived with the bill, which is then settled to finish the order
            $table->dateTime('bill_taken_at')->nullable()->after('bill_requested_at');
        });
    }

    /**
     * Reverse the migrations
     */
    public function down(): void
    {
        Schema::table('dnd__restaurant_order', function (Blueprint $table) {
            $table->dropColumn('bill_taken_at');
        });

        Schema::table('dnd__restaurant_work', function (Blueprint $table) {
            $table->dropColumn('billing');
        });
    }
};
