<?php

namespace App\Models\DnD\Compendium\Traits;

use App\Models\DnD\Compendium\Interfaces\AbstractTrait;

/**
 * A variable of a trait, which the formulas and descriptions of the trait can use by its code
 * @inheritdoc
 * @property int position The order of the variable among the variables of the trait
 * @property string type Whether the variable is set for each creature or asked for when the trait is used
 * @property string name What the variable is for, such as "Bite damage"
 * @property string code The variable formulas use it by, such as BITE_DAMAGE
 */
class TraitVariable extends AbstractTrait
{
    /** @inheritdoc */
    public const string TABLE_NAME = 'dnd__compendium_trait_variable';
    /** @inheritdoc */
    protected $table = self::TABLE_NAME;

    //| Types

    /** Given a value by each creature the trait is added to, such as the damage dice of a bite */
    public const string TYPE_SET = 'set';
    /** Asked for each time the trait is used */
    public const string TYPE_PROMPT = 'prompt';

    /** The types a variable can have */
    public const array TYPES = [self::TYPE_SET, self::TYPE_PROMPT];
}
