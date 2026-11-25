<?php

namespace App\Models\DnD\Compendium;

use App\Models\DnD\Compendium\Interfaces\DndCompendiumModel;

/**
 * A modifier to the resistance or weakness to the given element
 * @inheritdoc
 * @property string element The element code for this modifier
 * @property int stage The amount to modify this resistance by, or the damage taken off when it is damage reduction
 * @property int cap The grade the modifier can't take the resistance past, from -3 for greater vulnerability to 3 for
 * greater resistance. An increase can't raise it above the cap, and a reduction can't lower it below
 * @property bool is_reduction Whether the stage is a flat amount taken off the damage after resistance, rather than a
 * change to the resistance
 */
class ResistanceModifier extends DndCompendiumModel
{
    /** @inheritdoc */
    public const string TABLE_NAME = 'dnd__compendium_resistance_modifier';
    /** @inheritdoc */
    protected $table = self::TABLE_NAME;

    /** @var int The highest grade of resistance, greater resistance. Its negative is greater vulnerability */
    public const int MAX_GRADE = 3;

    /** @inheritdoc */
    protected $fillable = ['element', 'stage', 'cap', 'is_reduction'];

    /** @inheritdoc */
    protected $casts = [
        'stage' => 'integer',
        'cap' => 'integer',
        'is_reduction' => 'boolean',
    ];
}
