<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. Meals note whether they finished cooking without a cook there, as only those burn
     */
    public function up(): void
    {
        Schema::table('dnd__restaurant_meal', function (Blueprint $table) {
            // Whether no cook was there when the meal finished cooking
            $table->boolean('unattended')->default(false)->after('burnt');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('dnd__restaurant_meal', function (Blueprint $table) {
            $table->dropColumn('unattended');
        });
    }
};
