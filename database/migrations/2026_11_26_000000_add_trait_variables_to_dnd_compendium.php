<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. Gives traits variables of their own that their formulas can use: set variables, which each
     * creature with the trait gives a value, and prompt variables, which are asked for when the trait is used
     */
    public function up(): void
    {
        Schema::create('dnd__compendium_trait_variable', function (Blueprint $table) {
            $table->uuid('uuid')->primary();
            $table->foreignUuid('trait_uuid');
            // The order among the variables of the trait
            $table->integer('position')->default(0);
            // One of the types of the trait variable model, set or prompt
            $table->string('type', 16);
            // What the variable is for, such as "Bite damage"
            $table->string('name', 64);
            // The variable formulas use it by, such as BITE_DAMAGE
            $table->string('code', 32);
            $table->timestamps();

            $table->unique(['trait_uuid', 'code'], 'trait_variable_unique');
            $this->addLink($table, 'trait_variable_link', 'trait_uuid', 'trait');
        });

        Schema::create('dnd__compendium_statblock_trait_value', function (Blueprint $table) {
            $table->uuid('uuid')->primary();
            $table->foreignUuid('statblock_trait_uuid');
            // The code of the set variable of the trait the value is for
            $table->string('code', 32);
            // Put in place of the variable as written, so it can be a number, a die such as 1d8 or a formula
            $table->string('value');
            $table->timestamps();

            $table->unique(['statblock_trait_uuid', 'code'], 'statblock_trait_value_unique');
            $this->addLink($table, 'statblock_trait_value_link', 'statblock_trait_uuid', 'statblock_trait');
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
        Schema::dropIfExists('dnd__compendium_statblock_trait_value');
        Schema::dropIfExists('dnd__compendium_trait_variable');
    }
};
