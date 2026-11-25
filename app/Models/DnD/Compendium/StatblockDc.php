<?php

namespace App\Models\DnD\Compendium;

use App\Models\DnD\Compendium\Interfaces\DndCompendiumModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A DC of a creature, such as the DC of its wizard spells. Formulas use it as a variable by its code, which takes the
 * value of its formula for the creature
 * @inheritdoc
 * @property string statblock_uuid The uuid of the statblock this DC belongs to
 * @property int position The order of the DC among the DCs of the creature
 * @property string name What the DC is for, such as "Spell save (wizard)"
 * @property string code The variable formulas use the DC by, such as SPELL_SAVE_WIZARD
 * @property string formula What the DC comes to, such as 8+PROF+INT
 */
class StatblockDc extends DndCompendiumModel
{
    /** @inheritdoc */
    public const string TABLE_NAME = 'dnd__compendium_statblock_dc';
    /** @inheritdoc */
    protected $table = self::TABLE_NAME;

    /** The pattern codes follow, so they can be written in formulas: capitals, digits and underscores, starting with a capital */
    public const string CODE_PATTERN = '/^[A-Z][A-Z0-9_]*$/';
    /** The longest a code can be */
    public const int CODE_LENGTH = 32;

    //| Relationships

    /**
     * The relationship for the statblock this DC belongs to
     * @return BelongsTo
     */
    public function Statblock(): BelongsTo {
        return $this->belongsTo(Statblock::class, 'statblock_uuid', 'uuid');
    }
}
