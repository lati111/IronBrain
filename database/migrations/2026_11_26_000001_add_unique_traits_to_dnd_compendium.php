<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. Lets a trait be unique to one creature, which only that creature can have and is left out of
     * the lists of every other
     */
    public function up(): void
    {
        Schema::table('dnd__compendium_trait', function (Blueprint $table) {
            // The creature the trait is unique to, or null for a trait any creature can have
            $table->foreignUuid('statblock_uuid')->nullable()->after('description');

            $table->foreign('statblock_uuid', 'trait_statblock_link')
                ->references('uuid')
                ->on('dnd__compendium_statblock')
                ->onDelete('cascade')
                ->onUpdate('no action');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('dnd__compendium_trait', function (Blueprint $table) {
            $table->dropForeign('trait_statblock_link');
            $table->dropColumn('statblock_uuid');
        });
    }
};
