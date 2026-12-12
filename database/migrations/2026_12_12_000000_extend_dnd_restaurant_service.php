<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Run the migrations. Meals note whether they finished cooking unattended, and recipes and meals keep how long they
     * stay hot or cold, how long they are fresh and when they finished and cooled. Cookers move out of the equipment
     * into a table of their own, keeping their uuids so the meals cooking in them and the boosts on them stay linked,
     * each starting out as a stove with the pieces it had stored and owned as its amount. Recipes can ask for a type of
     * cooker, and equipment can be a cooker modifier that turns one type of cooker into another with a conversion rate.
     * Equipment no longer has a speed multiplier, and its size, cleaning time and quality stats can be left empty so a
     * variant takes them from its parent. Meals keep where their quality came from and the cleaning speed of employees
     * is now their cleaning skill. Everything that happens during a service is kept as an event, and employees can clean
     * tables, which gives the table a clean bonus that a group takes along once they are seated
     */
    public function up(): void
    {
        Schema::table('dnd__restaurant_recipe', function (Blueprint $table) {
            $table->renameColumn('fresh_for', 'temperature_for');
            $table->renameColumn('good_for', 'servable_for');
        });

        Schema::table('dnd__restaurant_recipe', function (Blueprint $table) {
            // The type of cooker the recipe is cooked in, or null for any
            $table->string('cooker_type', 16)->nullable()->after('type');
            // In minutes
            $table->integer('fresh_for')->default(30)->after('consume_time');
            $table->integer('fresh_bonus')->default(2)->after('fresh_for');
            // Hot or cold, or null for a meal that is served at any temperature
            $table->string('temperature')->nullable()->after('fresh_bonus');
            // How many minutes on a cooker it takes to get from lukewarm back to hot or cold
            $table->integer('temperature_time')->default(0)->after('temperature_for');
            // The quality lost by reheating a meal that had gone fully lukewarm, less for one that was still warm
            $table->integer('reheat_penalty')->default(0)->after('temperature_time');
        });

        Schema::create('dnd__restaurant_cooker', function (Blueprint $table) {
            $table->uuid('uuid')->primary();
            $table->foreignUuid('restaurant_uuid');

            $table->string('name', 64);
            $table->text('description')->nullable();
            // Holds the internal code of a CookerType
            $table->string('type', 16);
            $table->decimal('multiplier', 8, 2)->default(1.0);
            $table->integer('quality_bonus')->default(0);
            $table->decimal('quality_multiplier', 8, 2)->default(1.0);
            // How many of the cooker the restaurant has, each of which cooks one meal at a time
            $table->integer('amount')->default(0);

            $table->timestamps();

            $table->foreign('restaurant_uuid')->references('uuid')->on('dnd__restaurant_restaurant')->onDelete('cascade')->onUpdate('no action');
        });

        $now = now();
        foreach (DB::table('dnd__restaurant_equipment')->where('category', 'cooker')->get() as $cooker) {
            $amount = DB::table('dnd__restaurant_owned_equipment')->where('equipment_uuid', $cooker->uuid)->sum('amount')
                + DB::table('dnd__restaurant_storage_equipment')->where('equipment_uuid', $cooker->uuid)->sum('amount');

            DB::table('dnd__restaurant_cooker')->insert([
                'uuid'               => $cooker->uuid,
                'restaurant_uuid'    => $cooker->restaurant_uuid,
                'name'               => $cooker->name,
                'description'        => $cooker->description,
                'type'               => 'stove',
                'multiplier'         => $cooker->multiplier,
                'quality_bonus'      => $cooker->quality_bonus,
                'quality_multiplier' => $cooker->quality_multiplier,
                'amount'             => (int) $amount,
                'created_at'         => $now,
                'updated_at'         => $now,
            ]);
        }

        Schema::table('dnd__restaurant_active_boost', function (Blueprint $table) {
            // The cooker it is on, of which it can be on a single piece
            $table->foreignUuid('cooker_uuid')->nullable()->after('equipment_uuid');
            $table->foreign('cooker_uuid')->references('uuid')->on('dnd__restaurant_cooker')->onDelete('cascade')->onUpdate('no action');
        });

        DB::table('dnd__restaurant_active_boost')
            ->whereIn('equipment_uuid', DB::table('dnd__restaurant_cooker')->select('uuid'))
            ->update(['cooker_uuid' => DB::raw('equipment_uuid'), 'equipment_uuid' => null]);

        Schema::table('dnd__restaurant_meal', function (Blueprint $table) {
            $table->dropForeign(['cooker_uuid']);
            $table->foreign('cooker_uuid')->references('uuid')->on('dnd__restaurant_cooker')->onDelete('cascade')->onUpdate('no action');
        });

        DB::table('dnd__restaurant_equipment')->where('category', 'cooker')->delete();

        Schema::table('dnd__restaurant_equipment', function (Blueprint $table) {
            $table->dropColumn('multiplier');
            $table->decimal('size', 8, 2)->nullable()->default(null)->change();
            $table->decimal('cleaning_time', 8, 2)->nullable()->default(null)->change();
            $table->integer('quality_bonus')->nullable()->default(null)->change();
            $table->decimal('quality_multiplier', 8, 2)->nullable()->default(null)->change();
            // For a cooker modifier, the type of cooker it goes on and the type it makes that cooker act as
            $table->string('modifier_from', 16)->nullable()->after('category');
            $table->string('modifier_to', 16)->nullable()->after('modifier_from');
            // For a cooker modifier, the percentage of the quality that is kept, where the rest is added to the cooking time
            $table->decimal('conversion_rate', 5, 2)->nullable()->after('modifier_to');
        });

        Schema::table('dnd__restaurant_employee', function (Blueprint $table) {
            $table->renameColumn('cleaning_speed', 'cleaning_skill');
        });

        Schema::table('dnd__restaurant_meal', function (Blueprint $table) {
            // Whether no cook was there when the meal finished cooking
            $table->boolean('unattended')->default(false)->after('burnt');
            $table->dateTime('finished_at')->nullable()->after('cooking_ends_at');
            // When the meal left the cooker, null while it is in one
            $table->dateTime('cooled_at')->nullable()->after('finished_at');
            // The minutes of cooking a reheat needs, null for the first time it cooks
            $table->float('reheat_minutes')->nullable()->after('cooled_at');
            // The true quality lost to being reheated, added up
            $table->float('reheat_loss')->default(0)->after('reheat_minutes');
            // The percentage of the quality kept by the cooker modifier it was cooked with, which is 100 without one
            $table->decimal('conversion_rate', 5, 2)->default(100)->after('cooker_slot');
            // Who and what the quality came from, as the prepper, the equipment of each stage and the minutes each cook cooked
            $table->json('quality_sources')->nullable();
        });

        Schema::table('dnd__restaurant_served_meal', function (Blueprint $table) {
            $table->dateTime('finished_at')->nullable()->after('expires_at');
            $table->dateTime('cooled_at')->nullable()->after('finished_at');
            $table->integer('fresh_for_bonus')->default(0)->after('cooled_at');
        });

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
     * Reverse the migrations. Cookers return to the equipment as owned pieces, which loses their type, the cooker
     * modifiers and events are removed, and variants take the stats they inherited as their own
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

        Schema::dropIfExists('dnd__restaurant_event');

        Schema::table('dnd__restaurant_served_meal', function (Blueprint $table) {
            $table->dropColumn(['finished_at', 'cooled_at', 'fresh_for_bonus']);
        });

        Schema::table('dnd__restaurant_meal', function (Blueprint $table) {
            $table->dropColumn([
                'unattended', 'finished_at', 'cooled_at', 'reheat_minutes', 'reheat_loss', 'conversion_rate',
                'quality_sources',
            ]);
        });

        Schema::table('dnd__restaurant_employee', function (Blueprint $table) {
            $table->renameColumn('cleaning_skill', 'cleaning_speed');
        });

        DB::table('dnd__restaurant_equipment')->where('category', 'cooker_modifier')->delete();

        $defaults = ['size' => 1, 'cleaning_time' => 0, 'quality_bonus' => 0, 'quality_multiplier' => 0];
        $bases = DB::table('dnd__restaurant_equipment')->get()->keyBy('uuid');
        foreach ($bases as $equipment) {
            $values = [];
            foreach ($defaults as $column => $default) {
                if ($equipment->$column !== null) continue;
                $values[$column] = $bases[$equipment->parent_uuid]->$column ?? $default;
            }

            if ($values !== []) DB::table('dnd__restaurant_equipment')->where('uuid', $equipment->uuid)->update($values);
        }

        Schema::table('dnd__restaurant_equipment', function (Blueprint $table) {
            $table->dropColumn(['modifier_from', 'modifier_to', 'conversion_rate']);
            $table->decimal('size', 8, 2)->default(1)->nullable(false)->change();
            $table->decimal('cleaning_time', 8, 2)->default(0)->nullable(false)->change();
            $table->integer('quality_bonus')->default(0)->nullable(false)->change();
            $table->decimal('quality_multiplier', 8, 2)->default(0)->nullable(false)->change();
            $table->decimal('multiplier', 8, 2)->default(1.0)->after('cleaning_time');
        });

        $now = now();
        foreach (DB::table('dnd__restaurant_cooker')->get() as $cooker) {
            DB::table('dnd__restaurant_equipment')->insert([
                'uuid'               => $cooker->uuid,
                'restaurant_uuid'    => $cooker->restaurant_uuid,
                'name'               => $cooker->name,
                'description'        => $cooker->description,
                'category'           => 'cooker',
                'multiplier'         => $cooker->multiplier,
                'quality_bonus'      => $cooker->quality_bonus,
                'quality_multiplier' => $cooker->quality_multiplier,
                'requires_storage'   => false,
                'created_at'         => $now,
                'updated_at'         => $now,
            ]);

            if ($cooker->amount > 0) {
                DB::table('dnd__restaurant_owned_equipment')->insert([
                    'uuid'            => (string) Str::uuid(),
                    'restaurant_uuid' => $cooker->restaurant_uuid,
                    'equipment_uuid'  => $cooker->uuid,
                    'amount'          => $cooker->amount,
                    'created_at'      => $now,
                    'updated_at'      => $now,
                ]);
            }
        }

        Schema::table('dnd__restaurant_meal', function (Blueprint $table) {
            $table->dropForeign(['cooker_uuid']);
            $table->foreign('cooker_uuid')->references('uuid')->on('dnd__restaurant_equipment')->onDelete('cascade')->onUpdate('no action');
        });

        DB::table('dnd__restaurant_active_boost')->whereNotNull('cooker_uuid')->update(['equipment_uuid' => DB::raw('cooker_uuid')]);

        Schema::table('dnd__restaurant_active_boost', function (Blueprint $table) {
            $table->dropForeign(['cooker_uuid']);
            $table->dropColumn('cooker_uuid');
        });

        Schema::dropIfExists('dnd__restaurant_cooker');

        Schema::table('dnd__restaurant_recipe', function (Blueprint $table) {
            $table->dropColumn(['cooker_type', 'fresh_for', 'fresh_bonus', 'temperature', 'temperature_time', 'reheat_penalty']);
        });

        Schema::table('dnd__restaurant_recipe', function (Blueprint $table) {
            $table->renameColumn('temperature_for', 'fresh_for');
            $table->renameColumn('servable_for', 'good_for');
        });
    }
};
