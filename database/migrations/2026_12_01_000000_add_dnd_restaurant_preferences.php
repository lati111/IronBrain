<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The tables of the models that have the preferences */
    private const array TABLES = ['dnd__restaurant_guest', 'dnd__restaurant_guest_preset', 'dnd__restaurant_customer'];

    /**
     * Run the migrations. Guests, guest presets and customers get a kitchen preference in place of preferring prepared
     * meals, and a sales preference. Those that preferred prepared meals keep preferring them, and the others ignore
     * the kitchen
     */
    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('kitchen_preference')->default('prefers');
                $table->string('sales_preference')->default('prefers');
            });

            DB::table($name)->where('prefer_prepared', false)->update(['kitchen_preference' => 'ignores']);

            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn('prefer_prepared');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->boolean('prefer_prepared')->default(false);
            });

            DB::table($name)->where('kitchen_preference', '!=', 'ignores')->update(['prefer_prepared' => true]);

            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn(['kitchen_preference', 'sales_preference']);
            });
        }
    }
};
