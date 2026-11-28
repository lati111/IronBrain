<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. Customers seated at the same table are split into groups, and orders are placed per group
     * instead of per table. Orders keep how long other groups shared their table, which counts against the service
     */
    public function up(): void
    {
        Schema::table('dnd__restaurant_customer', function (Blueprint $table) {
            // The group the customer sits with at their table, numbered from 1 for each table
            $table->unsignedInteger('table_group')->nullable()->after('seat');
        });

        // Everyone already seated shares the first group
        DB::table('dnd__restaurant_customer')->whereNotNull('table_uuid')->update(['table_group' => 1]);

        Schema::table('dnd__restaurant_work', function (Blueprint $table) {
            // The group the customer being seated is put in at the table
            $table->unsignedInteger('group')->nullable()->after('seat');
        });

        Schema::table('dnd__restaurant_order', function (Blueprint $table) {
            // The group of the table the order is for
            $table->unsignedInteger('group')->default(1)->after('table_uuid');
            // The minutes the order has been going added up times the number of other groups at the table at the time
            $table->decimal('crowd_minutes', 12, 2)->default(0)->after('workload_minutes');
        });
    }

    /**
     * Reverse the migrations
     */
    public function down(): void
    {
        Schema::table('dnd__restaurant_order', function (Blueprint $table) {
            $table->dropColumn(['group', 'crowd_minutes']);
        });

        Schema::table('dnd__restaurant_work', function (Blueprint $table) {
            $table->dropColumn('group');
        });

        Schema::table('dnd__restaurant_customer', function (Blueprint $table) {
            $table->dropColumn('table_group');
        });
    }
};
