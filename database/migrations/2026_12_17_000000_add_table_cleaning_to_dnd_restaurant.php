<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. Employees can clean tables, which gives the table a clean status that a group takes along as a
     * satisfaction bonus once they are seated. The jobs of a table cleaner are kept for the employee doing them
     */
    public function up(): void
    {
        Schema::table('dnd__restaurant_table', function (Blueprint $table) {
            // The cleaning skill of whoever cleaned the table, until a group is seated. Empty while the table is not clean
            $table->decimal('clean_bonus', 8, 2)->nullable()->after('capacity');
        });

        Schema::table('dnd__restaurant_customer', function (Blueprint $table) {
            // The clean bonus of the table they were seated at, until it counts for the next order at their table
            $table->decimal('clean_bonus', 8, 2)->default(0)->after('entrance_wait');
        });

        Schema::table('dnd__restaurant_order', function (Blueprint $table) {
            // The clean bonus of the table when the group was seated, in satisfaction
            $table->decimal('clean_bonus', 8, 2)->default(0)->after('entrance_wait');
        });

        Schema::table('dnd__restaurant_work', function (Blueprint $table) {
            // The employee cleaning a table, who works through their own queue
            $table->foreignUuid('employee_uuid')->nullable()->after('table_uuid');
            $table->foreign('employee_uuid')->references('uuid')->on('dnd__restaurant_employee')->onDelete('cascade')->onUpdate('no action');
        });
    }

    /**
     * Reverse the migrations
     */
    public function down(): void
    {
        Schema::table('dnd__restaurant_work', function (Blueprint $table) {
            $table->dropForeign(['employee_uuid']);
            $table->dropColumn('employee_uuid');
        });

        Schema::table('dnd__restaurant_order', function (Blueprint $table) {
            $table->dropColumn('clean_bonus');
        });

        Schema::table('dnd__restaurant_customer', function (Blueprint $table) {
            $table->dropColumn('clean_bonus');
        });

        Schema::table('dnd__restaurant_table', function (Blueprint $table) {
            $table->dropColumn('clean_bonus');
        });
    }
};
