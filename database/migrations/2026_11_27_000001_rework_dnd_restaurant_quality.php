<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. A meal's quality is split into the true quality that has to meet its difficulty and the
     * bonus quality that doesn't, tracked per stage. Ingredients get a difficulty and employees a prep quality. Orders
     * track the quality of their service, and a portion's satisfaction becomes that of its meal and of the service
     * together, so it is no longer a whole number. The multiplier of a meal's equipment now adds true quality at the
     * stage it is used, rather than multiplying the roll
     */
    public function up(): void
    {
        Schema::table('dnd__restaurant_employee', function (Blueprint $table) {
            // The quality the employee adds to the meals they prep
            $table->integer('prep_quality')->default(0)->after('prep_speed');
        });

        Schema::table('dnd__restaurant_ingredient', function (Blueprint $table) {
            // Added to the difficulty of the meals made with it
            $table->integer('difficulty')->default(0)->after('quality');
        });

        Schema::table('dnd__restaurant_meal', function (Blueprint $table) {
            // What the prep added to the true quality, and the prep equipment to the bonus quality
            $table->integer('prep_quality')->default(0)->after('quality_bonus');
            $table->integer('prep_equipment_bonus')->default(0)->after('prep_quality');
            // The true quality the multipliers of the prep and cooking equipment added, on the quality the meal had then
            $table->decimal('prep_multiplier', 10, 2)->default(0)->after('prep_equipment_bonus');
            $table->decimal('cooking_multiplier', 10, 2)->default(0)->after('equipment_bonus');
            $table->integer('ingredient_difficulty')->default(0)->after('ingredient_quality');
            // The quality lost while done in the cooker without a cook
            $table->decimal('burnt', 10, 2)->default(0)->after('cooking_skill');
            $table->dropColumn('equipment_multiplier');
        });

        Schema::table('dnd__restaurant_served_meal', function (Blueprint $table) {
            $table->decimal('quality', 8, 2)->nullable()->change();
            // What each stage of the meal added to the quality, keyed by stage
            $table->json('quality_stages')->nullable()->after('quality');
        });

        Schema::table('dnd__restaurant_customer', function (Blueprint $table) {
            // Minutes waited at the entrance, until counted against the service of the next order at their table
            $table->unsignedInteger('entrance_wait')->default(0)->after('entered_at');
        });

        Schema::table('dnd__restaurant_order', function (Blueprint $table) {
            // Minutes the table may wait for its food before the service suffers
            $table->unsignedInteger('wait_offset')->default(10)->after('discount');
            // Minutes waited at the entrance and for the waiter to come take the order
            $table->unsignedInteger('entrance_wait')->default(0)->after('wait_offset');
            $table->decimal('order_wait', 10, 2)->default(0)->after('entrance_wait');
            // Minutes the order has been going, and those minutes added up times the hospitality of the waiter and times
            // the share of the service lost to the waiter's other tables, which the service quality follows from
            $table->decimal('service_minutes', 10, 2)->default(0)->after('order_wait');
            $table->decimal('hospitality_minutes', 12, 2)->default(0)->after('service_minutes');
            $table->decimal('workload_minutes', 12, 2)->default(0)->after('hospitality_minutes');
            $table->dateTime('bill_requested_at')->nullable()->after('fulfilled_at');
        });

        Schema::table('dnd__restaurant_order_item', function (Blueprint $table) {
            $table->decimal('satisfaction', 4, 2)->nullable()->change();
            // How satisfied the customer was with the meal alone, once it was served
            $table->decimal('meal_satisfaction', 4, 2)->nullable()->after('satisfaction');
            // The quality of the portion served, kept for the bill as the plate is gone once eaten
            $table->decimal('quality', 8, 2)->nullable()->after('meal_satisfaction');
            $table->json('quality_stages')->nullable()->after('quality');
        });
    }

    /**
     * Reverse the migrations
     */
    public function down(): void
    {
        Schema::table('dnd__restaurant_order_item', function (Blueprint $table) {
            $table->dropColumn(['meal_satisfaction', 'quality', 'quality_stages']);
            $table->unsignedTinyInteger('satisfaction')->nullable()->change();
        });

        Schema::table('dnd__restaurant_order', function (Blueprint $table) {
            $table->dropColumn(['wait_offset', 'entrance_wait', 'order_wait', 'service_minutes', 'hospitality_minutes', 'workload_minutes', 'bill_requested_at']);
        });

        Schema::table('dnd__restaurant_customer', function (Blueprint $table) {
            $table->dropColumn('entrance_wait');
        });

        Schema::table('dnd__restaurant_served_meal', function (Blueprint $table) {
            $table->dropColumn('quality_stages');
            $table->integer('quality')->nullable()->change();
        });

        Schema::table('dnd__restaurant_meal', function (Blueprint $table) {
            $table->dropColumn(['prep_quality', 'prep_equipment_bonus', 'prep_multiplier', 'cooking_multiplier', 'ingredient_difficulty', 'burnt']);
            $table->decimal('equipment_multiplier', 8, 2)->default(0)->after('equipment_bonus');
        });

        Schema::table('dnd__restaurant_ingredient', function (Blueprint $table) {
            $table->dropColumn('difficulty');
        });

        Schema::table('dnd__restaurant_employee', function (Blueprint $table) {
            $table->dropColumn('prep_quality');
        });
    }
};
