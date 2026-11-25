<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. Lets the effects of an action branch: effects are ordered, and can trigger another action or
     * give a condition. Also adds creature DCs, resource increases, resistance caps, reaction triggers, usage limits,
     * half damage on a successful save and legendary actions
     */
    public function up(): void
    {
        //| Effects
        Schema::table('dnd__compendium_effect', function (Blueprint $table) {
            // The order among the effects it is listed with
            $table->integer('position')->default(0)->after('uuid');
        });

        Schema::create('dnd__compendium_trigger_action_effect', function (Blueprint $table) {
            $table->uuid('uuid')->primary();
            $table->foreignUuid('effect_uuid');
            $table->foreignUuid('action_uuid');
            $table->timestamps();

            $this->addLink($table, 'trigger_action_effect_link_1', 'effect_uuid', 'effect');
            $this->addLink($table, 'trigger_action_effect_link_2', 'action_uuid', 'action');
        });

        Schema::create('dnd__compendium_condition_effect', function (Blueprint $table) {
            $table->uuid('uuid')->primary();
            $table->foreignUuid('effect_uuid');
            // The code of the condition, such as POISONED
            $table->string('condition', 64);
            // One of the durations of the condition effect model
            $table->unsignedTinyInteger('duration')->default(0);
            // How many rounds, minutes or hours it lasts, for durations that are counted
            $table->unsignedSmallInteger('duration_amount')->nullable();
            $table->timestamps();

            $this->addLink($table, 'condition_effect_link', 'effect_uuid', 'effect');
        });

        // Only a successful saving throw has this effect, which halves the damage of a failed one
        Schema::create('dnd__compendium_half_damage_effect', function (Blueprint $table) {
            $table->uuid('uuid')->primary();
            $table->foreignUuid('effect_uuid');
            $table->timestamps();

            $this->addLink($table, 'half_damage_effect_link', 'effect_uuid', 'effect');
        });

        //| Reactions
        Schema::create('dnd__compendium_reaction_trigger', function (Blueprint $table) {
            $table->uuid('uuid')->primary();
            $table->foreignUuid('action_uuid')->unique();
            // One of the events of the reaction triggers enum, such as HIT, or CUSTOM for triggers used by hand
            $table->string('event', 32);
            // Narrows the event down, such as "melee", "athletics" or the code of an element or condition
            $table->string('tag', 64)->nullable();
            // SELF, ALLY or ENEMY
            $table->string('target', 16)->default('SELF');
            // Null for any distance
            $table->unsignedSmallInteger('range_ft')->nullable();
            // When during the roll the reaction happens, for events that come with a roll
            $table->string('timing', 16)->nullable();
            // The trigger written out, for CUSTOM triggers
            $table->string('custom')->nullable();
            $table->timestamps();

            $this->addLink($table, 'reaction_trigger_link', 'action_uuid', 'action');
        });

        // Changes the roll that triggered the reaction
        Schema::create('dnd__compendium_reaction_modifier_effect', function (Blueprint $table) {
            $table->uuid('uuid')->primary();
            $table->foreignUuid('effect_uuid');
            // One of the modifiers of the reaction modifier effect model
            $table->string('modifier', 32);
            $table->string('formula')->nullable();
            // The element a resistance change is for, or null for the element of the damage
            $table->string('element', 32)->nullable();
            // The percentage of damage taken off, or the stages a resistance changes by
            $table->smallInteger('amount')->nullable();
            $table->timestamps();

            $this->addLink($table, 'reaction_modifier_effect_link', 'effect_uuid', 'effect');
        });

        //| Actions
        Schema::table('dnd__compendium_action', function (Blueprint $table) {
            // One of the limits of the action model
            $table->unsignedTinyInteger('limit_type')->default(0)->after('description');
            // A formula, for limits per rest
            $table->string('limit_uses')->nullable()->after('limit_type');
            // Recharges when a roll of the die lands between min and max, for actions that recharge
            $table->unsignedTinyInteger('recharge_min')->nullable()->after('limit_uses');
            $table->unsignedTinyInteger('recharge_max')->nullable()->after('recharge_min');
            $table->unsignedTinyInteger('recharge_die')->nullable()->after('recharge_max');
            // How many of the creature's legendary actions it spends, for legendary actions
            $table->unsignedTinyInteger('legendary_cost')->default(1)->after('recharge_die');
        });

        //| Traits
        Schema::table('dnd__compendium_resource_trait', function (Blueprint $table) {
            // Adds to a resource another trait gives, rather than giving the resource itself
            $table->boolean('is_increase')->default(false)->after('cap_formula');
        });

        Schema::table('dnd__compendium_resistance_modifier', function (Blueprint $table) {
            // The grade the resistance can't be taken past, from -3 for greater vulnerability to 3 for greater
            // resistance. An increase can't raise it above the cap, and a reduction can't lower it below
            $table->tinyInteger('cap')->default(3)->after('stage');
            // Takes the stage off the damage after resistance, rather than changing the resistance
            $table->boolean('is_reduction')->default(false)->after('cap');
        });

        // Base modifiers become ones capped at their stage, and the others are uncapped
        DB::table('dnd__compendium_resistance_modifier')
            ->where('is_base', true)
            ->update(['cap' => DB::raw('GREATEST(-3, LEAST(3, stage))')]);
        DB::table('dnd__compendium_resistance_modifier')
            ->where('is_base', false)
            ->where('stage', '<', 0)
            ->update(['cap' => -3]);

        Schema::table('dnd__compendium_resistance_modifier', function (Blueprint $table) {
            $table->dropColumn('is_base');
        });

        //| Statblocks
        Schema::table('dnd__compendium_statblock', function (Blueprint $table) {
            // A formula, so it can follow the creature's dexterity
            $table->string('base_ac')->default('10+DEX')->change();
            // Regained at the start of the creature's turn
            $table->unsignedTinyInteger('legendary_actions')->default(0)->after('proficiency_bonus');
        });

        Schema::create('dnd__compendium_statblock_dc', function (Blueprint $table) {
            $table->uuid('uuid')->primary();
            $table->foreignUuid('statblock_uuid');
            $table->integer('position')->default(0);
            // What the DC is for, such as "Spell save (wizard)"
            $table->string('name', 64);
            // The variable formulas use the DC by, such as SPELL_SAVE_WIZARD
            $table->string('code', 32);
            $table->string('formula');
            $table->timestamps();

            $table->unique(['statblock_uuid', 'code'], 'statblock_dc_unique');
            $this->addLink($table, 'statblock_dc_link', 'statblock_uuid', 'statblock');
        });
    }

    /**
     * Adds a cascading foreign key to another compendium table. Named explicitly, as the generated names exceed MySQL's
     * 64 character limit
     * @param string $reference The referenced table, without the compendium prefix
     */
    private function addLink(Blueprint $table, string $name, string $column, string $reference, string $referenceColumn = 'uuid'): void
    {
        $table->foreign($column, $name)
            ->references($referenceColumn)
            ->on('dnd__compendium_' . $reference)
            ->onDelete('cascade')
            ->onUpdate('no action');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        //| Statblocks
        Schema::dropIfExists('dnd__compendium_statblock_dc');

        // Armor classes that are formulas can't be kept as a number, so they go back to the old default
        DB::table('dnd__compendium_statblock')->whereRaw("base_ac NOT REGEXP '^[0-9]+$'")->update(['base_ac' => '10']);
        Schema::table('dnd__compendium_statblock', function (Blueprint $table) {
            $table->dropColumn('legendary_actions');
            $table->integer('base_ac')->default(10)->change();
        });

        //| Traits
        Schema::table('dnd__compendium_resistance_modifier', function (Blueprint $table) {
            $table->boolean('is_base')->default(false)->after('stage');
            $table->dropColumn(['cap', 'is_reduction']);
        });

        Schema::table('dnd__compendium_resource_trait', function (Blueprint $table) {
            $table->dropColumn('is_increase');
        });

        //| Actions
        Schema::table('dnd__compendium_action', function (Blueprint $table) {
            $table->dropColumn(['limit_type', 'limit_uses', 'recharge_min', 'recharge_max', 'recharge_die', 'legendary_cost']);
        });

        //| Reactions
        Schema::dropIfExists('dnd__compendium_reaction_modifier_effect');
        Schema::dropIfExists('dnd__compendium_reaction_trigger');

        //| Effects
        Schema::dropIfExists('dnd__compendium_half_damage_effect');
        Schema::dropIfExists('dnd__compendium_condition_effect');
        Schema::dropIfExists('dnd__compendium_trigger_action_effect');

        Schema::table('dnd__compendium_effect', function (Blueprint $table) {
            $table->dropColumn('position');
        });
    }
};
