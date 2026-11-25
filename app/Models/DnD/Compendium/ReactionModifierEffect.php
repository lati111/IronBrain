<?php

namespace App\Models\DnD\Compendium;

use App\Models\DnD\Compendium\Interfaces\DndCompendiumModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An effect of a reaction that changes the roll that triggered it, or the damage that comes from it, such as giving an
 * attack disadvantage, adding to the armor class against it or halving its damage
 * @inheritdoc
 * @property string effect_uuid The uuid of the effect this modifier belongs to
 * @property string modifier What it changes, as one of the modifiers below
 * @property string|null formula The amount added or taken off, for modifiers with a formula
 * @property string|null element The element a resistance change is for, or null for the element of the damage
 * @property int|null amount The percentage of damage taken off, or the stages a resistance changes by
 */
class ReactionModifierEffect extends DndCompendiumModel
{
    /** @inheritdoc */
    public const string TABLE_NAME = 'dnd__compendium_reaction_modifier_effect';
    /** @inheritdoc */
    protected $table = self::TABLE_NAME;

    /** @inheritdoc */
    protected $casts = [
        'amount' => 'integer',
    ];

    //| Modifiers

    /** The roll is made with advantage */
    public const string ADVANTAGE = 'ADVANTAGE';
    /** The roll is made with disadvantage */
    public const string DISADVANTAGE = 'DISADVANTAGE';
    /** A formula is added to the roll, or taken off when it is negative */
    public const string ROLL_BONUS = 'ROLL_BONUS';
    /** A formula is added to the armor class against the roll, or taken off when it is negative */
    public const string AC_BONUS = 'AC_BONUS';
    /** The roll is made again, and the new roll is used */
    public const string REROLL = 'REROLL';
    /** A flat amount is taken off the damage */
    public const string DAMAGE_REDUCTION = 'DAMAGE_REDUCTION';
    /** A percentage is taken off the damage */
    public const string DAMAGE_PERCENT = 'DAMAGE_PERCENT';
    /** The resistance to the damage changes by a number of stages */
    public const string RESISTANCE = 'RESISTANCE';
    /** What triggered the reaction has no effect, such as a spell being countered */
    public const string NEGATE = 'NEGATE';

    /** What each modifier needs besides itself: a formula, a percentage, a resistance change or nothing */
    public const array MODIFIERS = [
        self::ADVANTAGE => null,
        self::DISADVANTAGE => null,
        self::ROLL_BONUS => 'formula',
        self::AC_BONUS => 'formula',
        self::REROLL => null,
        self::DAMAGE_REDUCTION => 'formula',
        self::DAMAGE_PERCENT => 'percent',
        self::RESISTANCE => 'resistance',
        self::NEGATE => null,
    ];

    /** How many stages a resistance change can be at most, either way */
    public const int MAX_STAGES = 6;

    //| Relationships

    /**
     * The relationship for the effect this modifier belongs to
     * @return BelongsTo
     */
    public function Effect(): BelongsTo {
        return $this->belongsTo(Effect::class, 'effect_uuid', 'uuid');
    }
}
