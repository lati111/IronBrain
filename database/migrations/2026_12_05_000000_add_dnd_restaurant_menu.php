<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The tables of the models that have the menu preference */
    private const array TABLES = ['dnd__restaurant_guest', 'dnd__restaurant_guest_preset', 'dnd__restaurant_customer'];

    /**
     * Run the migrations. Recipes can be taken off the menu, and menu presets save which recipes are on it. Guests,
     * guest presets and customers get a menu preference, which has them order from the menu only by default
     */
    public function up(): void
    {
        Schema::table('dnd__restaurant_recipe', function (Blueprint $table) {
            $table->boolean('on_menu')->default(true);
        });

        Schema::create('dnd__restaurant_menu_preset', function (Blueprint $table) {
            $table->uuid('uuid')->primary();
            $table->foreignUuid('restaurant_uuid');

            $table->string('name', 64);
            // The uuids of the recipes that are on the menu
            $table->json('recipes');

            $table->timestamps();

            $table->foreign('restaurant_uuid')->references('uuid')->on('dnd__restaurant_restaurant')->onDelete('cascade')->onUpdate('no action');
        });

        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('menu_preference')->default('on_menu');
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
                $table->dropColumn('menu_preference');
            });
        }

        Schema::dropIfExists('dnd__restaurant_menu_preset');

        Schema::table('dnd__restaurant_recipe', function (Blueprint $table) {
            $table->dropColumn('on_menu');
        });
    }
};
