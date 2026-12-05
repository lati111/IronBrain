<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Run the migrations. Cookers move out of the equipment into a table of their own, keeping their uuids so the meals
     * cooking in them and the boosts on them stay linked. Each starts out as a stove, with the pieces it had stored and
     * owned as its amount. Boosts on a cooker get a column of their own, recipes can ask for a type of cooker, and
     * equipment can be a cooker modifier that turns one type of cooker into another
     */
    public function up(): void
    {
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
            // For a cooker modifier, the type of cooker it goes on and the type it makes that cooker act as
            $table->string('modifier_from', 16)->nullable()->after('category');
            $table->string('modifier_to', 16)->nullable()->after('modifier_from');
        });

        Schema::table('dnd__restaurant_recipe', function (Blueprint $table) {
            // The type of cooker the recipe is cooked in, or null for any
            $table->string('cooker_type', 16)->nullable()->after('type');
        });
    }

    /**
     * Reverse the migrations. Cookers return to the equipment as owned pieces, which loses their type, and the cooker
     * modifiers are removed
     */
    public function down(): void
    {
        Schema::table('dnd__restaurant_recipe', function (Blueprint $table) {
            $table->dropColumn('cooker_type');
        });

        DB::table('dnd__restaurant_equipment')->where('category', 'cooker_modifier')->delete();

        Schema::table('dnd__restaurant_equipment', function (Blueprint $table) {
            $table->dropColumn(['modifier_from', 'modifier_to']);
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
    }
};
