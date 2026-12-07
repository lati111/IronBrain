<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. Equipment no longer has a speed multiplier, which only cookers have. Its size, cleaning time
     * and quality stats can be left empty, so a variant takes them from the equipment it is a variant of, and cooker
     * modifiers get a conversion rate, which the meals cooked with one keep. Meals also keep where their quality came from,
     * and the cleaning speed of employees is now their cleaning skill
     */
    public function up(): void
    {
        Schema::table('dnd__restaurant_equipment', function (Blueprint $table) {
            $table->dropColumn('multiplier');
            $table->decimal('size', 8, 2)->nullable()->default(null)->change();
            $table->decimal('cleaning_time', 8, 2)->nullable()->default(null)->change();
            $table->integer('quality_bonus')->nullable()->default(null)->change();
            $table->decimal('quality_multiplier', 8, 2)->nullable()->default(null)->change();
            // For a cooker modifier, the percentage of the quality that is kept, where the rest is added to the cooking time
            $table->decimal('conversion_rate', 5, 2)->nullable()->after('modifier_to');
        });

        Schema::table('dnd__restaurant_employee', function (Blueprint $table) {
            $table->renameColumn('cleaning_speed', 'cleaning_skill');
        });

        Schema::table('dnd__restaurant_meal', function (Blueprint $table) {
            // The percentage of the quality kept by the cooker modifier it was cooked with, which is 100 without one
            $table->decimal('conversion_rate', 5, 2)->default(100)->after('cooker_slot');
            // Who and what the quality came from, as the prepper, the equipment of each stage and the minutes each cook cooked
            $table->json('quality_sources')->nullable();
        });
    }

    /**
     * Reverse the migrations. Variants take the stats they inherited as their own, and the multiplier returns at its
     * default
     */
    public function down(): void
    {
        Schema::table('dnd__restaurant_employee', function (Blueprint $table) {
            $table->renameColumn('cleaning_skill', 'cleaning_speed');
        });

        Schema::table('dnd__restaurant_meal', function (Blueprint $table) {
            $table->dropColumn(['conversion_rate', 'quality_sources']);
        });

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
            $table->dropColumn('conversion_rate');
            $table->decimal('size', 8, 2)->default(1)->nullable(false)->change();
            $table->decimal('cleaning_time', 8, 2)->default(0)->nullable(false)->change();
            $table->integer('quality_bonus')->default(0)->nullable(false)->change();
            $table->decimal('quality_multiplier', 8, 2)->default(0)->nullable(false)->change();
            $table->decimal('multiplier', 8, 2)->default(1.0)->after('cleaning_time');
        });
    }
};
