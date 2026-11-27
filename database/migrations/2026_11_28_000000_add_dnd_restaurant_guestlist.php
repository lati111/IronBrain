<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. Recipes and ingredients get comma separated tags. The guestlist is added: groups that are expected on a date
     * in a phase of the day, and the guests of a day, who are existing customers with the order they place by themselves, or
     * random guests. Random guest presets can be saved with their own order, where they stand in for a guest that is made
     * up anew each time. Guests and presets can be set to order manually instead. Customers keep a copy of that order and
     * its budget, so it can be placed once they are seated and their order is taken. Orders count the auto-order parts that
     * were swapped or taken off while taking it
     */
    public function up(): void
    {
        Schema::table('dnd__restaurant_recipe', function (Blueprint $table) {
            // Comma separated, such as "vegetarian,meat"
            $table->string('tags', 255)->nullable()->after('category');
        });

        Schema::table('dnd__restaurant_ingredient', function (Blueprint $table) {
            // Comma separated, such as "meat". Recipes using the ingredient gain them
            $table->string('tags', 255)->nullable()->after('category');
        });

        Schema::create('dnd__restaurant_guest_group', function (Blueprint $table) {
            $table->uuid('uuid')->primary();
            $table->foreignUuid('restaurant_uuid');

            // The day of the restaurant's calendar the group is expected on
            $table->date('date');
            // The phase of the day the group is expected in
            $table->string('phase', 16)->default('opening');
            // When the group arrives at the entrance during service, in the restaurant's time. Set once the service is running
            $table->dateTime('arrives_at')->nullable();
            // When the group was last sent to the entrance, in the restaurant's time
            $table->dateTime('added_at')->nullable();

            $table->timestamps();

            $table->foreign('restaurant_uuid')->references('uuid')->on('dnd__restaurant_restaurant')->onDelete('cascade')->onUpdate('no action');
        });

        Schema::create('dnd__restaurant_guest_preset', function (Blueprint $table) {
            $table->uuid('uuid')->primary();
            $table->foreignUuid('restaurant_uuid');

            $table->string('name', 64);
            $table->string('hidden_name', 64)->nullable();
            $table->text('description')->nullable();
            $table->unsignedTinyInteger('tip_expectation')->default(3);
            $table->decimal('tip_rate', 8, 2)->default(0);
            $table->decimal('tip_cap', 10, 2)->default(0);
            // The phases the guest can be filled into a day in, or null for any
            $table->json('phases')->nullable();
            // From 1 for the most common guest to 10 for the rarest, which decides how often they are filled into a day
            $table->unsignedTinyInteger('rarity')->default(5);
            $table->decimal('budget', 10, 2)->nullable();
            $table->boolean('prefer_prepared')->default(false);
            $table->json('auto_order')->nullable();
            // The budget and chance of the lunch and extended meals, keyed by meal. The budget of the main meal is the budget above
            $table->json('meals')->nullable();
            // Whether they order at the table, ignoring their own order
            $table->boolean('manual_order')->default(false);

            $table->timestamps();

            $table->foreign('restaurant_uuid')->references('uuid')->on('dnd__restaurant_restaurant')->onDelete('cascade')->onUpdate('no action');
        });

        Schema::create('dnd__restaurant_guest', function (Blueprint $table) {
            $table->uuid('uuid')->primary();
            $table->foreignUuid('restaurant_uuid');
            // Null while the guest is on the guestlist of their day without being in a group
            $table->foreignUuid('group_uuid')->nullable();
            // The day of the restaurant's calendar the guest is expected on, which is the day of their group
            $table->date('date');
            // The phase of the day the guest is expected in, which is the phase of their group while they are in one
            $table->string('phase', 16)->default('opening');
            // Set for a guest that is an existing customer, who takes their name and tips from the customer
            $table->foreignUuid('customer_uuid')->nullable();
            // Set for a random guest, who takes everything from the preset and so has nothing of their own
            $table->foreignUuid('preset_uuid')->nullable();
            // How many customers a random guest arrives as, together
            $table->unsignedTinyInteger('quantity')->default(1);

            // The most the guest spends in total, tips included. Null when there is no limit
            $table->decimal('budget', 10, 2)->nullable();
            // Whether they go for meals that are already cooking or cooked when they have the choice
            $table->boolean('prefer_prepared')->default(false);
            // What they order, as a list of options with a recipe_uuid or criteria (type, category, tags, forbidden tags, ingredients) and a budget
            $table->json('auto_order')->nullable();
            // The budget and chance of the lunch and extended meals, keyed by meal. The budget of the main meal is the budget above
            $table->json('meals')->nullable();
            // Whether they order at the table, ignoring their own order
            $table->boolean('manual_order')->default(false);

            $table->timestamps();

            $table->foreign('restaurant_uuid')->references('uuid')->on('dnd__restaurant_restaurant')->onDelete('cascade')->onUpdate('no action');
            $table->foreign('group_uuid')->references('uuid')->on('dnd__restaurant_guest_group')->onDelete('set null')->onUpdate('no action');
            $table->foreign('customer_uuid')->references('uuid')->on('dnd__restaurant_customer')->onDelete('cascade')->onUpdate('no action');
            $table->foreign('preset_uuid')->references('uuid')->on('dnd__restaurant_guest_preset')->onDelete('cascade')->onUpdate('no action');
        });

        Schema::table('dnd__restaurant_customer', function (Blueprint $table) {
            $table->decimal('budget', 10, 2)->nullable()->after('tip_cap');
            $table->boolean('prefer_prepared')->default(false)->after('budget');
            // Emptied once the order is placed
            $table->json('auto_order')->nullable()->after('prefer_prepared');
            // What the customer orders when put on the guestlist, kept from the last time so it is the same on any day
            $table->json('guest_order')->nullable()->after('auto_order');
            // The group of the guestlist the customer arrived with, who are seated together
            $table->uuid('guest_group_uuid')->nullable()->after('guest_order');

            $table->foreign('guest_group_uuid')->references('uuid')->on('dnd__restaurant_guest_group')->onDelete('set null')->onUpdate('no action');
        });

        Schema::table('dnd__restaurant_order', function (Blueprint $table) {
            // Each costs the service of the order a point of quality, for a recipe swapped for another
            $table->unsignedSmallInteger('substitutions')->default(0)->after('order_wait');
            // Each costs a point of satisfaction, for a part of an auto-order that couldn't be accepted
            $table->unsignedSmallInteger('removals')->default(0)->after('substitutions');
        });
    }

    /**
     * Reverse the migrations
     */
    public function down(): void
    {
        Schema::table('dnd__restaurant_order', function (Blueprint $table) {
            $table->dropColumn(['substitutions', 'removals']);
        });

        Schema::table('dnd__restaurant_customer', function (Blueprint $table) {
            $table->dropForeign(['guest_group_uuid']);
            $table->dropColumn(['budget', 'prefer_prepared', 'auto_order', 'guest_order', 'guest_group_uuid']);
        });

        Schema::dropIfExists('dnd__restaurant_guest');
        Schema::dropIfExists('dnd__restaurant_guest_preset');
        Schema::dropIfExists('dnd__restaurant_guest_group');

        Schema::table('dnd__restaurant_ingredient', function (Blueprint $table) {
            $table->dropColumn('tags');
        });

        Schema::table('dnd__restaurant_recipe', function (Blueprint $table) {
            $table->dropColumn('tags');
        });
    }
};
