<?php

namespace App\Models\DnD\Compendium;

use App\Models\DnD\Compendium\Interfaces\DndCompendiumModel;
use App\Models\DnD\Compendium\Traits\ActionTrait;
use App\Models\DnD\Compendium\Traits\CompendiumTrait;
use App\Models\DnD\Compendium\Traits\ProficiencyTrait;
use App\Models\DnD\Compendium\Traits\ResistanceModifierTrait;
use App\Models\DnD\Compendium\Traits\ResourceTrait;
use App\Models\DnD\Compendium\Traits\RollModifierTrait;
use App\Models\DnD\Compendium\Traits\StatTrait;
use App\Models\DnD\Compendium\Traits\TraitVariable;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A statblock for a character, monster or NPC
 * @inheritdoc
 * @property string name The display name for this statblock
 * @property int base_size The base size for this creature before modifications, where 0 is medium
 * @property string base_ac The formula of the base AC for this creature, such as 10+DEX
 * @property int base_hp The base HP value for this creature
 * @property int temp_hp The temp HP value for this creature
 * @property int proficiency_bonus The proficiency bonus for this creature
 * @property int legendary_actions How many legendary actions the creature can take between its turns, regained at the start of its turn
 * @property int base_strength The base strength stat for this creature
 * @property int base_dexterity The base dexterity stat for this creature
 * @property int base_constitution The base constitution stat for this creature
 * @property int base_intelligence The base intelligence stat for this creature
 * @property int base_wisdom The base wisdom stat for this creature
 * @property int base_charisma The base charisma stat for this creature
 * @property int base_walk_speed The base walk speed for this creature
 * @property float save_strength The saving throw proficiency level for strength, 0 for none, 0.5 for half, 1 for proficient and 2 for expertise
 * @property float save_dexterity The saving throw proficiency level for dexterity
 * @property float save_constitution The saving throw proficiency level for constitution
 * @property float save_intelligence The saving throw proficiency level for intelligence
 * @property float save_wisdom The saving throw proficiency level for wisdom
 * @property float save_charisma The saving throw proficiency level for charisma
 * @property int|null base_swim_speed The base swim speed for this creature
 * @property int|null base_climb_speed The base climb speed for this creature
 * @property int|null base_fly_speed The base fly speed for this creature
 * @property int|null base_burrow_speed The base burrow speed for this creature
 */
class Statblock extends DndCompendiumModel
{
    /** @inheritdoc */
    public const string TABLE_NAME = 'dnd__compendium_statblock';
    /** @inheritdoc */
    protected $table = self::TABLE_NAME;

    /** @var string The armor class creatures start with, which follows their dexterity */
    public const string DEFAULT_AC = '10+DEX';

    /** @var int How many legendary actions a creature can have at most */
    public const int MAX_LEGENDARY_ACTIONS = 10;

    /** @var array<int, string> The sizes a creature can have, by their step from medium */
    public const array SIZES = [
        -2 => 'Tiny',
        -1 => 'Small',
        0 => 'Medium',
        1 => 'Large',
        2 => 'Huge',
        3 => 'Gargantuan',
    ];

    /** @var array<string, string> The ability scores of a statblock, by column */
    public const array ABILITIES = [
        'base_strength' => 'STR',
        'base_dexterity' => 'DEX',
        'base_constitution' => 'CON',
        'base_intelligence' => 'INT',
        'base_wisdom' => 'WIS',
        'base_charisma' => 'CHA',
    ];

    /** @var string[] The saving throw proficiency columns of a statblock, one for each ability */
    public const array SAVES = [
        'save_strength',
        'save_dexterity',
        'save_constitution',
        'save_intelligence',
        'save_wisdom',
        'save_charisma',
    ];

    /** @var float[] The proficiency levels a saving throw can have */
    public const array SAVE_LEVELS = [0, 0.5, 1, 2];

    /** @var array<string, string> The speeds of a statblock, by column. Only walking speed is always set */
    public const array SPEEDS = [
        'base_walk_speed' => 'Walk',
        'base_swim_speed' => 'Swim',
        'base_climb_speed' => 'Climb',
        'base_fly_speed' => 'Fly',
        'base_burrow_speed' => 'Burrow',
    ];

    //| Relationships

    /**
     * The relationship for the trait links of this statblock
     * @return HasMany
     */
    public function Traits(): HasMany {
        return $this->hasMany(StatblockTrait::class, 'statblock_uuid', 'uuid');
    }

    /**
     * The relationship for the creature template links of this statblock
     * @return HasMany
     */
    public function CreatureTemplates(): HasMany {
        return $this->hasMany(StatblockCreatureTemplate::class, 'statblock_uuid', 'uuid');
    }

    /**
     * The relationship for the DCs of this statblock
     * @return HasMany
     */
    public function Dcs(): HasMany {
        return $this->hasMany(StatblockDc::class, 'statblock_uuid', 'uuid')->orderBy('position');
    }

    //| Actions

    /**
     * Makes the DCs of this statblock match the given ones, in the given order
     * @param array[] $dcs The name, code and formula of each DC
     */
    public function syncDcs(array $dcs): void
    {
        $this->Dcs()->delete();

        foreach (array_values($dcs) as $position => $data) {
            $dc = new StatblockDc();
            $dc->statblock_uuid = $this->uuid;
            $dc->position = $position;
            $dc->name = trim((string) $data['name']);
            $dc->code = (string) $data['code'];
            $dc->formula = trim((string) $data['formula']);
            $dc->save();
        }
    }

    /**
     * Add a creature template to this statblock
     * @param CreatureTemplate $template The template to add
     * @return StatblockCreatureTemplate The created link table
     */
    public function addCreatureTemplate(CreatureTemplate $template): StatblockCreatureTemplate
    {
        $link = new StatblockCreatureTemplate();
        $link->statblock_uuid = $this->uuid;
        $link->creature_template = $template->code;
        $link->save();

        return $link;
    }

    /**
     * Add a trait to this statblock
     * @param CompendiumTrait $trait The trait to add
     * @return StatblockTrait The created link table
     */
    public function addTrait(CompendiumTrait $trait): StatblockTrait
    {
        $link = new StatblockTrait();
        $link->statblock_uuid = $this->uuid;
        $link->trait_uuid = $trait->uuid;
        $link->save();

        return $link;
    }

    /**
     * Makes the creature templates of this statblock match the given codes
     * @param string[] $codes The codes of the creature templates it should have
     */
    public function syncCreatureTemplates(array $codes): void
    {
        $this->CreatureTemplates()->whereNotIn('creature_template', $codes)->delete();

        $existing = $this->CreatureTemplates()->pluck('creature_template')->all();
        foreach (array_diff($codes, $existing) as $code) {
            $link = new StatblockCreatureTemplate();
            $link->statblock_uuid = $this->uuid;
            $link->creature_template = $code;
            $link->save();
        }
    }

    /**
     * Makes the traits of this statblock match the given uuids
     * @param string[] $uuids The uuids of the traits it should have
     */
    public function syncTraits(array $uuids): void
    {
        $this->Traits()->whereNotIn('trait_uuid', $uuids)->delete();

        $existing = $this->Traits()->pluck('trait_uuid')->all();
        foreach (array_diff($uuids, $existing) as $uuid) {
            $link = new StatblockTrait();
            $link->statblock_uuid = $this->uuid;
            $link->trait_uuid = $uuid;
            $link->save();
        }
    }

    /**
     * Makes the values this statblock gives the set variables of its traits match the given ones. Values for traits it
     * doesn't have or variables the trait doesn't set are left out, as are empty values
     * @param array<string, array<string, string|null>> $values The values by the uuid of the trait and then the code of the variable
     */
    public function syncTraitValues(array $values): void
    {
        foreach ($this->Traits()->get() as $link) {
            $link->Values()->delete();

            $codes = TraitVariable::where('trait_uuid', $link->trait_uuid)
                ->where('type', TraitVariable::TYPE_SET)
                ->pluck('code')
                ->all();
            foreach ($values[$link->trait_uuid] ?? [] as $code => $text) {
                if (!in_array($code, $codes, true) || trim((string) $text) === '') {
                    continue;
                }

                $value = new StatblockTraitValue();
                $value->statblock_trait_uuid = $link->uuid;
                $value->code = (string) $code;
                $value->value = trim((string) $text);
                $value->save();
            }
        }
    }

    /**
     * The hasMany relationship to include the roll modifiers in the query
     * @return HasMany
     */
    public function actions(): HasMany
    {
        return
            $this->unconstrainedHasMany(Action::class, StatblockTrait::getTableName(), 'statblock_uuid', 'uuid')
            ->from(Action::getTableName())
            ->jointable(ActionTrait::getTableName(), Action::getTableName(), 'uuid', '=', 'action_uuid')
            ->jointable(CompendiumTrait::getTableName(), ActionTrait::getTableName(), 'trait_uuid', '=', 'uuid')
            ->jointable(StatblockTrait::getTableName(), CompendiumTrait::getTableName(), 'uuid', '=', 'trait_uuid')
            ->with('costs')
            ->select([
                sprintf('%s.uuid', Action::getTableName()),
                sprintf('%s.statblock_uuid', StatblockTrait::getTableName()),
                sprintf('%s.trait_uuid as source_uuid', StatblockTrait::getTableName()),
                sprintf('%s.name as source', CompendiumTrait::getTableName()),
                sprintf('%s.uuid as action_uuid', Action::getTableName()),
                sprintf('%s.name', Action::getTableName()),
                sprintf('%s.type', Action::getTableName()),
                sprintf('%s.description', Action::getTableName()),
            ]);
    }

    /**
     * The hasMany relationship to include the resistances in the query
     * @return HasMany
     */
    public function resistances(): HasMany {
        $creatureTemplateResistances = $this->hasMany(StatblockCreatureTemplate::class, 'statblock_uuid', 'uuid')
            ->select(sprintf('%s.element', ResistanceModifier::getTableName()))
            ->jointable(CreatureTemplate::getTableName(), StatblockCreatureTemplate::getTableName(), 'creature_template', '=', 'code')
            ->jointable(CreatureTemplateResistance::getTableName(), CreatureTemplate::getTableName(), 'code', '=', 'creature_template')
            ->jointable(ResistanceModifier::getTableName(), CreatureTemplateResistance::getTableName(), 'resistance_modifier_uuid', '=', 'uuid')
            ->orderBy(sprintf('%s.stage', ResistanceModifier::getTableName()), 'desc')
            ->select([
                sprintf('%s.statblock_uuid', StatblockCreatureTemplate::getTableName()),
                sprintf('%s.creature_template as source_uuid', StatblockCreatureTemplate::getTableName()),
                sprintf('%s.name as source', CreatureTemplate::getTableName()),
                sprintf('%s.element', ResistanceModifier::getTableName()),
                sprintf('%s.stage', ResistanceModifier::getTableName()),
                sprintf('%s.cap', ResistanceModifier::getTableName()),
                sprintf('%s.is_reduction', ResistanceModifier::getTableName()),
            ]);

        $traitResistances = $this->hasMany(StatblockTrait::class, 'statblock_uuid', 'uuid')
            ->select(sprintf('%s.element', ResistanceModifier::getTableName()))
            ->jointable(CompendiumTrait::getTableName(), StatblockTrait::getTableName(), 'trait_uuid', '=', 'uuid')
            ->jointable(ResistanceModifierTrait::getTableName(), CompendiumTrait::getTableName(), 'uuid', '=', 'trait_uuid')
            ->jointable(ResistanceModifier::getTableName(), ResistanceModifierTrait::getTableName(), 'resistance_modifier_uuid', '=', 'uuid')
            ->orderBy(sprintf('%s.stage', ResistanceModifier::getTableName()), 'desc')
            ->select([
                sprintf('%s.statblock_uuid', StatblockTrait::getTableName()),
                sprintf('%s.trait_uuid as source_uuid', StatblockTrait::getTableName()),
                sprintf('%s.name as source', CompendiumTrait::getTableName()),
                sprintf('%s.element', ResistanceModifier::getTableName()),
                sprintf('%s.stage', ResistanceModifier::getTableName()),
                sprintf('%s.cap', ResistanceModifier::getTableName()),
                sprintf('%s.is_reduction', ResistanceModifier::getTableName()),
            ]);

        return $creatureTemplateResistances->union($traitResistances->getQuery());
    }

    /**
     * The hasMany relationship to include the roll modifiers in the query
     * @return HasMany
     */
    public function statModifiers() :HasMany {
        return $this->hasMany(StatblockTrait::class, 'statblock_uuid', 'uuid')
            ->jointable(CompendiumTrait::getTableName(), StatblockTrait::getTableName(), 'trait_uuid', '=', 'uuid')
            ->jointable(StatTrait::getTableName(), CompendiumTrait::getTableName(), 'uuid', '=', 'trait_uuid')
            ->select([
                sprintf('%s.statblock_uuid', StatblockTrait::getTableName()),
                sprintf('%s.trait_uuid as source_uuid', StatblockTrait::getTableName()),
                sprintf('%s.name as source', CompendiumTrait::getTableName()),
                sprintf('%s.stat', StatTrait::getTableName()),
                sprintf('%s.formula', StatTrait::getTableName()),
            ]);
    }

    /**
     * The hasMany relationship to include the roll modifiers in the query
     * @return HasMany
     */
    public function rollModifiers() :HasMany {
        return $this->hasMany(StatblockTrait::class, 'statblock_uuid', 'uuid')
            ->jointable(CompendiumTrait::getTableName(), StatblockTrait::getTableName(), 'trait_uuid', '=', 'uuid')
            ->jointable(RollModifierTrait::getTableName(), CompendiumTrait::getTableName(), 'uuid', '=', 'trait_uuid')
            ->select([
                sprintf('%s.statblock_uuid', StatblockTrait::getTableName()),
                sprintf('%s.trait_uuid as source_uuid', StatblockTrait::getTableName()),
                sprintf('%s.name as source', CompendiumTrait::getTableName()),
                sprintf('%s.roll_type', RollModifierTrait::getTableName()),
                sprintf('%s.formula', RollModifierTrait::getTableName()),
            ]);
    }

    /**
     * The hasMany relationship to include the roll modifiers in the query
     * @return HasMany
     */
    public function proficiencies() :HasMany {
        return $this->hasMany(StatblockTrait::class, 'statblock_uuid', 'uuid')
            ->jointable(CompendiumTrait::getTableName(), StatblockTrait::getTableName(), 'trait_uuid', '=', 'uuid')
            ->jointable(ProficiencyTrait::getTableName(), CompendiumTrait::getTableName(), 'uuid', '=', 'trait_uuid')
            ->select([
                sprintf('%s.statblock_uuid', StatblockTrait::getTableName()),
                sprintf('%s.trait_uuid as source_uuid', StatblockTrait::getTableName()),
                sprintf('%s.name as source', CompendiumTrait::getTableName()),
                sprintf('%s.skill', ProficiencyTrait::getTableName()),
                sprintf('%s.proficiency_level', ProficiencyTrait::getTableName()),
            ]);
    }

    /**
     * The hasMany relationship to include the resources in the query
     * @return HasMany
     */
    public function resources() :HasMany {
        return $this->hasMany(StatblockTrait::class, 'statblock_uuid', 'uuid')
            ->jointable(CompendiumTrait::getTableName(), StatblockTrait::getTableName(), 'trait_uuid', '=', 'uuid')
            ->jointable(ResourceTrait::getTableName(), CompendiumTrait::getTableName(), 'uuid', '=', 'trait_uuid')
            ->jointable(Resource::getTableName(), ResourceTrait::getTableName(), 'resource_uuid', '=', 'uuid')
            ->select([
                sprintf('%s.statblock_uuid', StatblockTrait::getTableName()),
                sprintf('%s.trait_uuid as source_uuid', StatblockTrait::getTableName()),
                sprintf('%s.name as source', CompendiumTrait::getTableName()),
                sprintf('%s.cap_formula', ResourceTrait::getTableName()),
                sprintf('%s.code as resource_code', Resource::getTableName()),
                sprintf('%s.name as resource_name', Resource::getTableName()),
                sprintf('%s.recharge_interval', Resource::getTableName()),
                sprintf('%s.recharge_formula', Resource::getTableName()),
            ]);
    }
}
