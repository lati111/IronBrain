<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. Everything that happens during a service is kept as an event, so every player can follow it
     * in the event log and open what it was about
     */
    public function up(): void
    {
        Schema::create('dnd__restaurant_event', function (Blueprint $table) {
            $table->uuid('uuid')->primary();
            $table->foreignUuid('restaurant_uuid');

            $table->string('label', 128);
            // What the event opens, being an order, a bill, a meal or a customer, and the uuid of it. Both are empty for
            // an event with nothing to open
            $table->string('subject_type', 16)->nullable();
            $table->uuid('subject_uuid')->nullable();
            // When it happened, in the restaurant's time
            $table->dateTime('happened_at');
            // Set once the owner moves the clock on, after which it is no longer shown as a notification
            $table->boolean('cleared')->default(false);

            $table->timestamps();

            $table->foreign('restaurant_uuid')->references('uuid')->on('dnd__restaurant_restaurant')->onDelete('cascade')->onUpdate('no action');
            $table->index(['restaurant_uuid', 'happened_at']);
        });
    }

    /**
     * Reverse the migrations
     */
    public function down(): void
    {
        Schema::dropIfExists('dnd__restaurant_event');
    }
};
