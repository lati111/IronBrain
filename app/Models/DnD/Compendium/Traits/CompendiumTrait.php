<?php

namespace App\Models\DnD\Compendium\Traits;

use App\Models\DnD\Compendium\Action;
use App\Models\DnD\Compendium\Interfaces\DndCompendiumModel;
use App\Models\DnD\Compendium\ResistanceModifier;
use App\Models\DnD\Compendium\Resource;

/**
 * A trait that gives abilities, stat modifications or resource pools to a statblock
 * @inheritdoc
 * @property string name The display name for this trait
 * @property string description The description for this trait
 * @property string|null statblock_uuid The statblock the trait is unique to, or null for a trait any statblock can have
 */
class CompendiumTrait extends DndCompendiumModel
{
    /** @inheritdoc */
    public const string TABLE_NAME = 'dnd__compendium_trait';
    /** @inheritdoc */
    protected $table = self::TABLE_NAME;

    /**
     * Add a stat modifier to the trait
     * @param string $stat The stat to modify
     * @param string $formula The formula to modify the stat with
     * @return StatTrait The created link table
     */
    public function addStatModifier(string $stat, string $formula): StatTrait
    {
        $trait = new StatTrait();
        $trait->trait_uuid = $this->uuid;
        $trait->stat = $stat;
        $trait->formula = $formula;
        $trait->save();

        return $trait;
    }

    /**
     * Add a roll modifier to the trait
     * @param string $rollType The type of roll to affect
     * @param string $formula The formula to modify the roll with
     * @return RollModifierTrait The created link table
     */
    public function addRollModifier(string $rollType, string $formula): RollModifierTrait
    {
        $trait = new RollModifierTrait();
        $trait->trait_uuid = $this->uuid;
        $trait->roll_type = $rollType;
        $trait->formula = $formula;
        $trait->save();

        return $trait;
    }

    /**
     * Add a proficiency to the trait
     * @param string $skill The skill to gain proficiency in
     * @param float $level The proficiency level. 0.5 for half proficient, 1 for fully proficient and 2 for expertise
     * @return ProficiencyTrait The created link table
     */
    public function addProficiency(string $skill, float $level): ProficiencyTrait
    {
        $trait = new ProficiencyTrait();
        $trait->trait_uuid = $this->uuid;
        $trait->skill = $skill;
        $trait->proficiency_level = $level;
        $trait->save();

        return $trait;
    }

    /**
     * Add an action to the trait
     * @param Action $action The action to add
     * @return ActionTrait The created link table
     */
    public function addAction(Action $action): ActionTrait
    {
        $trait = new ActionTrait();
        $trait->trait_uuid = $this->uuid;
        $trait->action_uuid = $action->uuid;
        $trait->save();

        return $trait;
    }

    /**
     * Add a resource to the trait
     * @param Resource $resource The resource to add
     * @param string $formula The formula to determine the resource cap, or how much it is increased by
     * @param bool $increase Whether the trait adds to the resource as given by another trait, rather than giving it
     * @return ResourceTrait The created link table
     */
    public function addResource(Resource $resource, string $formula, bool $increase = false): ResourceTrait
    {
        $trait = new ResourceTrait();
        $trait->trait_uuid = $this->uuid;
        $trait->resource_uuid = $resource->uuid;
        $trait->cap_formula = $formula;
        $trait->is_increase = $increase;
        $trait->save();

        return $trait;
    }

    /**
     * Add a variable to the trait, which its formulas and descriptions can use by its code
     * @param string $type Whether it is set for each creature or asked for when the trait is used
     * @param string $name What the variable is for, such as "Bite damage"
     * @param string $code The variable formulas use it by, such as BITE_DAMAGE
     * @param int $position The order of the variable among the variables of the trait
     * @return TraitVariable The created variable
     */
    public function addVariable(string $type, string $name, string $code, int $position): TraitVariable
    {
        $variable = new TraitVariable();
        $variable->trait_uuid = $this->uuid;
        $variable->type = $type;
        $variable->name = $name;
        $variable->code = $code;
        $variable->position = $position;
        $variable->save();

        return $variable;
    }

    /**
     * Add a resistance modifier to the trait
     * @param ResistanceModifier $resistanceModifier The resistance modifier to add
     * @return ResistanceModifierTrait The created link table
     */
    public function addResistanceModifier(ResistanceModifier $resistanceModifier): ResistanceModifierTrait
    {
        $trait = new ResistanceModifierTrait();
        $trait->trait_uuid = $this->uuid;
        $trait->resistance_modifier_uuid = $resistanceModifier->uuid;
        $trait->save();

        return $trait;
    }
}
