<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. Customers get a name players see until whoever runs the restaurant reveals the real one, how
     * they tip, how fast they eat, what they order by themselves and the preferences they order with. The guestlist is
     * added: groups that are expected on a date in a phase of the day, and the guests of a day, who are existing
     * customers with the order they place by themselves, or random guests. Random guest presets can be saved with their
     * own order, where they stand in for a guest that is made up anew each time. Guests stay for a while and can extend
     * their stay. Customers at the same table are split into groups, which place their orders in rounds. Recipes get
     * tags, a time to eat them and can be taken off the menu, and menu presets save which recipes are on it.
     * A meal's quality is split into the true quality that has to meet its difficulty and the bonus quality that
     * doesn't, tracked per stage, and the quality of the service is tracked per order. Employees get a prep quality, a
     * cooking quality, a hospitality, a waiting capacity and a list of stations in place of a single one, and equipment
     * adds quality. Waiters clear the eaten plates away and take the bill.
     * Customers so far were known by their name to everyone, so they start revealed. None of them tip, eat at normal
     * speed, are seated in the first group of their table or care for the kitchen, so orders are paid as they were.
     * Employees keep the station they work in
     */
    public function up(): void
    {
        Schema::table('dnd__restaurant_equipment', function (Blueprint $table) {
            // What meals made with the equipment gain in quality: a flat amount, and a multiplier that adds up with those
            // of the other equipment used, so 0.1 and 0.2 together make 30% more
            $table->integer('quality_bonus')->default(0)->after('multiplier');
            $table->decimal('quality_multiplier', 8, 2)->default(0)->after('quality_bonus');
        });

        Schema::table('dnd__restaurant_employee', function (Blueprint $table) {
            // The quality the employee adds to the meals they prep
            $table->integer('prep_quality')->default(0)->after('prep_speed');
            // The quality a cook adds to the meals in the cookers over their whole cooking time, while they look after them
            $table->integer('cooking_quality')->default(0)->after('capacity');
            $table->integer('hospitality')->default(0)->after('cooking_quality');
            $table->unsignedInteger('waiting_capacity')->default(1)->after('hospitality');
            // The work areas the employee works in during service, as a list of prep, cooking or cleaning. Prep and cooking
            // can be combined, which halves the speed of prepping. Null while idle or waiting
            $table->json('stations')->nullable()->after('waiting_capacity');
        });

        DB::table('dnd__restaurant_employee')->whereNotNull('station')->update(['stations' => DB::raw('JSON_ARRAY(station)')]);

        Schema::table('dnd__restaurant_employee', function (Blueprint $table) {
            $table->dropColumn('station');
        });

        Schema::table('dnd__restaurant_recipe', function (Blueprint $table) {
            // Comma separated, such as "vegetarian,meat"
            $table->string('tags', 255)->nullable()->after('category');
            // In minutes, at normal eating speed
            $table->unsignedInteger('consume_time')->default(10)->after('cooking_time');
            $table->boolean('on_menu')->default(true);
        });

        Schema::table('dnd__restaurant_ingredient', function (Blueprint $table) {
            // Comma separated, such as "meat". Recipes using the ingredient gain them
            $table->string('tags', 255)->nullable()->after('category');
            // Added to the difficulty of the meals made with it
            $table->integer('difficulty')->default(0)->after('quality');
        });

        Schema::table('dnd__restaurant_meal', function (Blueprint $table) {
            // What the prep added to the true quality, and the prep equipment to the bonus quality
            $table->integer('prep_quality')->default(0)->after('quality_bonus');
            $table->integer('prep_equipment_bonus')->default(0)->after('prep_quality');
            // The true quality the multipliers of the prep and cooking equipment added, on the quality the meal had then
            $table->decimal('prep_multiplier', 10, 2)->default(0)->after('prep_equipment_bonus');
            $table->integer('ingredient_difficulty')->default(0)->after('ingredient_quality');
            // What the equipment used adds to the bonus quality
            $table->integer('equipment_bonus')->default(0)->after('fresh_for_bonus');
            $table->decimal('cooking_multiplier', 10, 2)->default(0)->after('equipment_bonus');
            // How the cooking went, in minutes of the restaurant's time spent cooking, of which were without a cook (a cook
            // busy prepping counting for part), and the skill of the cooks over it. The cooking quality follows from these
            $table->decimal('cooking_minutes', 10, 2)->default(0)->after('cooking_progress');
            $table->decimal('cooking_absent', 10, 2)->default(0)->after('cooking_minutes');
            $table->decimal('cooking_skill', 10, 2)->default(0)->after('cooking_absent');
            // The quality lost while done in the cooker without a cook
            $table->decimal('burnt', 10, 2)->default(0)->after('cooking_skill');
        });

        Schema::table('dnd__restaurant_served_meal', function (Blueprint $table) {
            $table->decimal('quality', 8, 2)->nullable()->change();
            // What each stage of the meal added to the quality, keyed by stage
            $table->json('quality_stages')->nullable()->after('quality');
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
            $table->json('auto_order')->nullable();
            // The budget and chance of the lunch and extended meals, keyed by meal. The budget of the main meal is the budget above
            $table->json('meals')->nullable();
            // Whether they order at the table, ignoring their own order
            $table->boolean('manual_order')->default(false);
            // In minutes. The stay is picked between its lowest and highest when they arrive, and the extension when
            // they extend their stay
            $table->unsignedInteger('stay_min')->default(45);
            $table->unsignedInteger('stay_max')->default(75);
            $table->unsignedInteger('extension_min')->default(45);
            $table->unsignedInteger('extension_max')->default(75);
            $table->unsignedInteger('max_stay')->default(180);

            $table->timestamps();

            $table->string('kitchen_preference')->default('prefers');
            $table->string('sales_preference')->default('prefers');
            $table->string('menu_preference')->default('on_menu');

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
            // What they order, as a list of options with a recipe_uuid or criteria (type, category, tags, forbidden tags, ingredients) and a budget
            $table->json('auto_order')->nullable();
            // The budget and chance of the lunch and extended meals, keyed by meal. The budget of the main meal is the budget above
            $table->json('meals')->nullable();
            // Whether they order at the table, ignoring their own order
            $table->boolean('manual_order')->default(false);
            // In minutes. The stay is picked between its lowest and highest when they arrive, and the extension when
            // they extend their stay
            $table->unsignedInteger('stay_min')->default(45);
            $table->unsignedInteger('stay_max')->default(75);
            $table->unsignedInteger('extension_min')->default(45);
            $table->unsignedInteger('extension_max')->default(75);
            $table->unsignedInteger('max_stay')->default(180);

            $table->timestamps();

            $table->string('kitchen_preference')->default('prefers');
            $table->string('sales_preference')->default('prefers');
            $table->string('menu_preference')->default('on_menu');

            $table->foreign('restaurant_uuid')->references('uuid')->on('dnd__restaurant_restaurant')->onDelete('cascade')->onUpdate('no action');
            $table->foreign('group_uuid')->references('uuid')->on('dnd__restaurant_guest_group')->onDelete('set null')->onUpdate('no action');
            $table->foreign('customer_uuid')->references('uuid')->on('dnd__restaurant_customer')->onDelete('cascade')->onUpdate('no action');
            $table->foreign('preset_uuid')->references('uuid')->on('dnd__restaurant_guest_preset')->onDelete('cascade')->onUpdate('no action');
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

        Schema::table('dnd__restaurant_customer', function (Blueprint $table) {
            // The group the customer sits with at their table, numbered from 1 for each table
            $table->unsignedInteger('table_group')->nullable()->after('seat');
            // Minutes waited at the entrance, until counted against the service of the next order at their table
            $table->unsignedInteger('entrance_wait')->default(0)->after('entered_at');

            // What players know the customer as, until their name is revealed
            $table->string('hidden_name', 64)->nullable()->after('name');
            $table->boolean('revealed')->default(false)->after('hidden_name');

            // How satisfied, from 1 to 5, a portion has to leave them to tip for it, what they tip for it as a
            // percentage of its price for each satisfaction from there on, and the most they tip for an order, in bits
            $table->unsignedTinyInteger('tip_expectation')->default(3)->after('description');
            $table->decimal('tip_rate', 8, 2)->default(0)->after('tip_expectation');
            $table->decimal('tip_cap', 10, 2)->default(0)->after('tip_rate');
            // How many minutes of a portion's consume time they get through in a minute
            $table->decimal('eating_speed', 5, 2)->default(1)->after('tip_cap');

            $table->decimal('budget', 10, 2)->nullable()->after('eating_speed');
            // Emptied once the order is placed
            $table->json('auto_order')->nullable()->after('budget');
            // What the customer orders when put on the guestlist, kept from the last time so it is the same on any day
            $table->json('guest_order')->nullable()->after('auto_order');
            // The times, stage and meals of the visit the customer is on, or null when they aren't at the restaurant
            $table->json('visit')->nullable()->after('guest_order');
            // The random guest the customer arrived from, which makes them temporary
            $table->uuid('guest_uuid')->nullable()->after('visit');
            // The group of the guestlist the customer arrived with, who are seated together
            $table->uuid('guest_group_uuid')->nullable()->after('guest_uuid');

            $table->string('kitchen_preference')->default('prefers');
            $table->string('sales_preference')->default('prefers');
            $table->string('menu_preference')->default('on_menu');

            $table->foreign('guest_uuid')->references('uuid')->on('dnd__restaurant_guest')->onDelete('cascade')->onUpdate('no action');
            $table->foreign('guest_group_uuid')->references('uuid')->on('dnd__restaurant_guest_group')->onDelete('set null')->onUpdate('no action');
        });

        DB::table('dnd__restaurant_customer')->update(['revealed' => true, 'kitchen_preference' => 'ignores']);
        // Everyone already seated shares the first group
        DB::table('dnd__restaurant_customer')->whereNotNull('table_uuid')->update(['table_group' => 1]);

        Schema::table('dnd__restaurant_order', function (Blueprint $table) {
            // The group of the table the order is for
            $table->unsignedInteger('group')->default(1)->after('table_uuid');
            $table->unsignedInteger('round')->default(1)->after('status');
            // When each round before the current one was ordered and how long it could take, by round
            $table->json('rounds')->nullable()->after('round');
            // Minutes the table may wait for its food before the service suffers
            $table->unsignedInteger('wait_offset')->default(10)->after('discount');
            // Minutes waited at the entrance and for the waiter to come take the order
            $table->unsignedInteger('entrance_wait')->default(0)->after('wait_offset');
            $table->decimal('order_wait', 10, 2)->default(0)->after('entrance_wait');
            // Each costs the service of the order a point of quality, for a recipe swapped for another
            $table->unsignedSmallInteger('substitutions')->default(0)->after('order_wait');
            // Each costs a point of satisfaction, for a part of an auto-order that couldn't be accepted
            $table->unsignedSmallInteger('removals')->default(0)->after('substitutions');
            // Minutes the order has been going, and those minutes added up times the hospitality of the waiter and times
            // the share of the service lost to the waiter's other tables, which the service quality follows from
            $table->decimal('service_minutes', 10, 2)->default(0)->after('removals');
            $table->decimal('hospitality_minutes', 12, 2)->default(0)->after('service_minutes');
            $table->decimal('workload_minutes', 12, 2)->default(0)->after('hospitality_minutes');
            // The minutes the order has been going added up times the number of other groups at the table at the time
            $table->decimal('crowd_minutes', 12, 2)->default(0)->after('workload_minutes');
            // In the restaurant's time, once every entry was eaten
            $table->dateTime('eaten_at')->nullable()->after('fulfilled_at');
            $table->dateTime('bill_requested_at')->nullable()->after('eaten_at');
            // When the waiter arrived with the bill, which is then settled to finish the order
            $table->dateTime('bill_taken_at')->nullable()->after('bill_requested_at');
        });

        Schema::table('dnd__restaurant_order_item', function (Blueprint $table) {
            $table->unsignedInteger('round')->default(1)->after('order_uuid');
            // In minutes of consume time, so a portion is eaten once it reaches the recipe's
            $table->decimal('consume_progress', 8, 2)->default(0)->after('consumed_at');
            $table->decimal('satisfaction', 4, 2)->nullable()->change();
            // How satisfied the customer was with the meal alone, once it was served
            $table->decimal('meal_satisfaction', 4, 2)->nullable()->after('satisfaction');
            // The quality of the portion served, kept for the bill as the plate is gone once eaten
            $table->decimal('quality', 8, 2)->nullable()->after('meal_satisfaction');
            $table->json('quality_stages')->nullable()->after('quality');
        });

        Schema::table('dnd__restaurant_work', function (Blueprint $table) {
            // The group the customer being seated is put in at the table
            $table->unsignedInteger('group')->nullable()->after('seat');
            // Whether a waiter's trip takes eaten plates back to the kitchen, instead of bringing them to the table
            $table->boolean('clearing')->default(false)->after('carrier_uuid');
            // Whether the waiter is taking the bill of the order, instead of taking the order itself
            $table->boolean('billing')->default(false)->after('clearing');
        });
    }

    /**
     * Reverse the migrations. Tips already paid stay part of their orders
     */
    public function down(): void
    {
        Schema::table('dnd__restaurant_work', function (Blueprint $table) {
            $table->dropColumn(['group', 'clearing', 'billing']);
        });

        Schema::table('dnd__restaurant_order_item', function (Blueprint $table) {
            $table->dropColumn(['round', 'consume_progress', 'meal_satisfaction', 'quality', 'quality_stages']);
            $table->unsignedTinyInteger('satisfaction')->nullable()->change();
        });

        Schema::table('dnd__restaurant_order', function (Blueprint $table) {
            $table->dropColumn([
                'group', 'round', 'rounds', 'wait_offset', 'entrance_wait', 'order_wait', 'substitutions', 'removals',
                'service_minutes', 'hospitality_minutes', 'workload_minutes', 'crowd_minutes', 'eaten_at',
                'bill_requested_at', 'bill_taken_at',
            ]);
        });

        Schema::table('dnd__restaurant_customer', function (Blueprint $table) {
            $table->dropForeign(['guest_uuid']);
            $table->dropForeign(['guest_group_uuid']);
            $table->dropColumn([
                'table_group', 'entrance_wait', 'hidden_name', 'revealed', 'tip_expectation', 'tip_rate', 'tip_cap',
                'eating_speed', 'budget', 'auto_order', 'guest_order', 'visit', 'guest_uuid', 'guest_group_uuid',
                'kitchen_preference', 'sales_preference', 'menu_preference',
            ]);
        });

        Schema::dropIfExists('dnd__restaurant_menu_preset');
        Schema::dropIfExists('dnd__restaurant_guest');
        Schema::dropIfExists('dnd__restaurant_guest_preset');
        Schema::dropIfExists('dnd__restaurant_guest_group');

        Schema::table('dnd__restaurant_served_meal', function (Blueprint $table) {
            $table->dropColumn('quality_stages');
            $table->integer('quality')->nullable()->change();
        });

        Schema::table('dnd__restaurant_meal', function (Blueprint $table) {
            $table->dropColumn([
                'prep_quality', 'prep_equipment_bonus', 'prep_multiplier', 'ingredient_difficulty', 'equipment_bonus',
                'cooking_multiplier', 'cooking_minutes', 'cooking_absent', 'cooking_skill', 'burnt',
            ]);
        });

        Schema::table('dnd__restaurant_ingredient', function (Blueprint $table) {
            $table->dropColumn(['tags', 'difficulty']);
        });

        Schema::table('dnd__restaurant_recipe', function (Blueprint $table) {
            $table->dropColumn(['tags', 'consume_time', 'on_menu']);
        });

        Schema::table('dnd__restaurant_employee', function (Blueprint $table) {
            $table->string('station', 16)->nullable()->after('waiting_capacity');
        });

        DB::table('dnd__restaurant_employee')->whereNotNull('stations')->update(['station' => DB::raw("JSON_UNQUOTE(JSON_EXTRACT(stations, '$[0]'))")]);

        Schema::table('dnd__restaurant_employee', function (Blueprint $table) {
            $table->dropColumn(['prep_quality', 'cooking_quality', 'hospitality', 'waiting_capacity', 'stations']);
        });

        Schema::table('dnd__restaurant_equipment', function (Blueprint $table) {
            $table->dropColumn(['quality_bonus', 'quality_multiplier']);
        });
    }
};
