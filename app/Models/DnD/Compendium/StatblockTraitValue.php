<?php

namespace App\Models\DnD\Compendium;

use App\Models\DnD\Compendium\Interfaces\DndCompendiumModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The value a creature gives a set variable of one of its traits, which is put in place of the variable in the
 * formulas and descriptions of that trait
 * @inheritdoc
 * @property string statblock_trait_uuid The uuid of the link granting the trait to the statblock
 * @property string code The code of the set variable the value is for, such as BITE_DAMAGE
 * @property string value What the variable stands for, such as 1d8
 */
class StatblockTraitValue extends DndCompendiumModel
{
    /** @inheritdoc */
    public const string TABLE_NAME = 'dnd__compendium_statblock_trait_value';
    /** @inheritdoc */
    protected $table = self::TABLE_NAME;

    //| Relationships

    /**
     * The relationship for the link granting the trait the value is for
     * @return BelongsTo
     */
    public function StatblockTrait(): BelongsTo {
        return $this->belongsTo(StatblockTrait::class, 'statblock_trait_uuid', 'uuid');
    }
}
