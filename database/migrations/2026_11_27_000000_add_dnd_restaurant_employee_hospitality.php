<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. Employees get a hospitality that adds to the quality of the service, and how many tables
     * they can wait at once. Employees so far add no hospitality and wait one table at a time
     */
    public function up(): void
    {
        Schema::table('dnd__restaurant_employee', function (Blueprint $table) {
            $table->integer('hospitality')->default(0)->after('cooking_quality');
            $table->unsignedInteger('waiting_capacity')->default(1)->after('hospitality');
        });
    }

    /**
     * Reverse the migrations
     */
    public function down(): void
    {
        Schema::table('dnd__restaurant_employee', function (Blueprint $table) {
            $table->dropColumn(['hospitality', 'waiting_capacity']);
        });
    }
};
