<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. Restaurants can set up supply orders, which pay for a set of ingredients and have them
     * delivered to the pile on the same date every month
     */
    public function up(): void
    {
        Schema::create('dnd__restaurant_supply_order', function (Blueprint $table) {
            $table->uuid('uuid')->primary();
            $table->foreignUuid('restaurant_uuid');
            $table->string('name', 255);
            // The day of the month it is delivered on. Months that are shorter get it on their last day
            $table->unsignedTinyInteger('day');
            // In bits
            $table->unsignedInteger('cost');
            // What is delivered, as ingredient_uuid and amount
            $table->json('items');
            // The restaurant's date it was last delivered on, or when it was set up
            $table->date('last_delivered_on');
            $table->timestamps();

            $table->foreign('restaurant_uuid')->references('uuid')->on('dnd__restaurant_restaurant')->onDelete('cascade')->onUpdate('no action');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('dnd__restaurant_supply_order');
    }
};
