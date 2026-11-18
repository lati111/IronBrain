<?php

namespace App\Models\DnD\Compendium;

use App\Models\DnD\Compendium\Interfaces\DndCompendiumModel;

/**
 * A saving throw to be made, triggering effects
 * @inheritdoc
 * @property string name The displayed name for the saving throw
 * @property string dc_formula The formula to determine the DC of the saving throw
 * @property string stat The stat that should be used in the saving throw
 * @property string|null tags The tags associated with this saving throw separated by ,
 */
class SavingThrow extends DndCompendiumModel
{
    /** @inheritdoc */
    public const string TABLE_NAME = 'dnd__compendium_saving_throw';
    /** @inheritdoc */
    protected $table = self::TABLE_NAME;
}
