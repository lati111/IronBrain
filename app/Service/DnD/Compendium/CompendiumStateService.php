<?php

namespace App\Service\DnD\Compendium;

use App\Models\DnD\Compendium\ActionCost;
use App\Models\DnD\Compendium\CreatureTemplate;
use App\Models\DnD\Compendium\CreatureTemplateResistance;
use App\Models\DnD\Compendium\ReactionTrigger;
use App\Models\DnD\Compendium\ResistanceModifier;
use App\Models\DnD\Compendium\Statblock;
use App\Models\DnD\Compendium\StatblockCreatureTemplate;
use App\Models\DnD\Compendium\StatblockDc;
use App\Models\DnD\Compendium\StatblockTrait;
use App\Models\DnD\Compendium\Traits\ActionTrait;
use App\Models\DnD\Compendium\Traits\CompendiumTrait;
use App\Models\DnD\Compendium\Traits\ProficiencyTrait;
use App\Models\DnD\Compendium\Traits\ResistanceModifierTrait;
use App\Models\DnD\Compendium\Traits\ResourceTrait;
use App\Models\DnD\Compendium\Traits\RollModifierTrait;
use App\Models\DnD\Compendium\Traits\StatTrait;
use App\Models\DnD\Compendium\Traits\TraitVariable;
use Illuminate\Support\Collection;

/**
 * Builds the state of the compendium page: every creature, along with the creature templates and traits they can be
 * given and everything those grant, so the page can show what a creature ends up with without asking again
 */
class CompendiumStateService
{
    public function __construct(private readonly ActionEffectService $effectService)
    {
    }

    /**
     * Gets the state of the compendium
     * @return array The creatures, creature templates and traits
     */
    public function getState(): array
    {
        return [
            'creatures' => $this->getCreatures(),
            'templates' => $this->getTemplates(),
            'traits' => $this->getTraits(),
        ];
    }

    //| Creatures

    /**
     * Gets every creature with its base stats, the codes and uuids of its creature templates and traits, and the values
     * it gives the set variables of its traits
     * @return array[] The creatures, by name
     */
    private function getCreatures(): array
    {
        $templates = StatblockCreatureTemplate::all()->groupBy('statblock_uuid');
        $traits = StatblockTrait::with('Values')->get()->groupBy('statblock_uuid');
        $dcs = StatblockDc::orderBy('position')->get()->groupBy('statblock_uuid');

        return Statblock::orderBy('name')->get()
            ->map(function (Statblock $statblock) use ($templates, $traits, $dcs) {
                $creature = [
                    'uuid' => $statblock->uuid,
                    'name' => $statblock->name,
                    'base_size' => (int) $statblock->base_size,
                    'base_ac' => (string) $statblock->base_ac,
                    'base_hp' => (int) $statblock->base_hp,
                    'temp_hp' => (int) $statblock->temp_hp,
                    'proficiency_bonus' => (int) $statblock->proficiency_bonus,
                    'legendary_actions' => (int) $statblock->legendary_actions,
                ];
                foreach (Statblock::SAVES as $column) {
                    $creature[$column] = (float) $statblock->$column;
                }
                foreach (array_keys(Statblock::ABILITIES) as $column) {
                    $creature[$column] = (int) $statblock->$column;
                }
                foreach (array_keys(Statblock::SPEEDS) as $column) {
                    $creature[$column] = $statblock->$column === null ? null : (int) $statblock->$column;
                }

                $creature['templates'] = $templates->get($statblock->uuid, collect())->pluck('creature_template')->values()->all();
                $creature['traits'] = $traits->get($statblock->uuid, collect())->pluck('trait_uuid')->values()->all();
                // An object even when empty, so the page can fill in values by the uuid of the trait
                $creature['trait_values'] = (object) $traits->get($statblock->uuid, collect())
                    ->mapWithKeys(fn (StatblockTrait $link) => [
                        $link->trait_uuid => (object) $link->Values->pluck('value', 'code')->all(),
                    ])
                    ->all();
                $creature['dcs'] = $dcs->get($statblock->uuid, collect())
                    ->map(fn (StatblockDc $dc) => ['name' => $dc->name, 'code' => $dc->code, 'formula' => $dc->formula])
                    ->values()->all();
                return $creature;
            })
            ->values()
            ->all();
    }

    //| Creature templates

    /**
     * Gets every creature template with the resistances it grants
     * @return array[] The creature templates, by name
     */
    private function getTemplates(): array
    {
        $resistances = CreatureTemplateResistance::with('ResistanceModifier')->get()->groupBy('creature_template');

        return CreatureTemplate::orderBy('name')->get()
            ->map(fn (CreatureTemplate $template) => [
                'code' => $template->code,
                'name' => $template->name,
                'type_rank' => $template->type_rank,
                'resistances' => $this->describeResistances($resistances->get($template->code, collect())),
            ])
            ->values()
            ->all();
    }

    //| Traits

    /**
     * Gets every trait with its variables and everything it grants
     * @return array[] The traits, by name
     */
    private function getTraits(): array
    {
        $variables = TraitVariable::orderBy('position')->get()->groupBy('trait_uuid');
        $stats = StatTrait::all()->groupBy('trait_uuid');
        $rolls = RollModifierTrait::all()->groupBy('trait_uuid');
        $proficiencies = ProficiencyTrait::all()->groupBy('trait_uuid');
        $actions = ActionTrait::with('Action')->get()->groupBy('trait_uuid');
        $effects = $this->effectService->describe($actions->flatten()->pluck('action_uuid')->all());
        $costs = ActionCost::with('Resource')->get()->groupBy('action_uuid');
        $triggers = ReactionTrigger::all()->keyBy('action_uuid');
        $resources = ResourceTrait::with('Resource')->get()->groupBy('trait_uuid');
        $resistances = ResistanceModifierTrait::with('ResistanceModifier')->get()->groupBy('trait_uuid');

        return CompendiumTrait::orderBy('name')->get()
            ->map(fn (CompendiumTrait $trait) => [
                'uuid' => $trait->uuid,
                'name' => $trait->name,
                'description' => $trait->description,
                'statblock_uuid' => $trait->statblock_uuid,
                'variables' => $variables->get($trait->uuid, collect())
                    ->map(fn (TraitVariable $variable) => [
                        'type' => $variable->type,
                        'name' => $variable->name,
                        'code' => $variable->code,
                    ])
                    ->values()->all(),
                'stats' => $stats->get($trait->uuid, collect())
                    ->map(fn (StatTrait $stat) => ['stat' => $stat->stat, 'formula' => $stat->formula])
                    ->values()->all(),
                'rolls' => $rolls->get($trait->uuid, collect())
                    ->map(fn (RollModifierTrait $roll) => ['roll_type' => $roll->roll_type, 'formula' => $roll->formula])
                    ->values()->all(),
                'proficiencies' => $proficiencies->get($trait->uuid, collect())
                    ->map(fn (ProficiencyTrait $proficiency) => [
                        'skill' => $proficiency->skill,
                        'level' => (float) $proficiency->proficiency_level,
                    ])
                    ->values()->all(),
                'actions' => $actions->get($trait->uuid, collect())
                    ->filter(fn (ActionTrait $link) => $link->Action !== null)
                    ->map(fn (ActionTrait $link) => [
                        'uuid' => $link->Action->uuid,
                        'name' => $link->Action->name,
                        'type' => (int) $link->Action->type,
                        'description' => $link->Action->description,
                        'limit_type' => (int) $link->Action->limit_type,
                        'limit_uses' => $link->Action->limit_uses,
                        'recharge_min' => $link->Action->recharge_min,
                        'recharge_max' => $link->Action->recharge_max,
                        'recharge_die' => $link->Action->recharge_die,
                        'legendary_cost' => (int) ($link->Action->legendary_cost ?? 1),
                        'effects' => $effects[$link->Action->uuid] ?? [],
                        'costs' => $costs->get($link->Action->uuid, collect())
                            ->filter(fn (ActionCost $cost) => $cost->Resource !== null)
                            ->map(fn (ActionCost $cost) => ['resource' => $cost->Resource->code, 'formula' => $cost->cost_formula])
                            ->values()->all(),
                        'trigger' => $this->describeTrigger($triggers->get($link->Action->uuid)),
                    ])
                    ->values()->all(),
                'resources' => $resources->get($trait->uuid, collect())
                    ->filter(fn (ResourceTrait $link) => $link->Resource !== null)
                    ->map(fn (ResourceTrait $link) => [
                        'code' => $link->Resource->code,
                        'name' => $link->Resource->name,
                        'cap_formula' => $link->cap_formula,
                        'recharge_interval' => (int) $link->Resource->recharge_interval,
                        'increase' => (bool) $link->is_increase,
                    ])
                    ->values()->all(),
                'resistances' => $this->describeResistances($resistances->get($trait->uuid, collect())),
            ])
            ->values()
            ->all();
    }

    /**
     * Describes what triggers a reaction
     * @param ReactionTrigger|null $trigger The trigger, if the action has one
     * @return array|null The event, tag, target, range, timing and custom condition, or null without a trigger
     */
    private function describeTrigger(?ReactionTrigger $trigger): ?array
    {
        if ($trigger === null) {
            return null;
        }

        return [
            'event' => $trigger->event,
            'tag' => $trigger->tag,
            'target' => $trigger->target,
            'range_ft' => $trigger->range_ft,
            'timing' => $trigger->timing,
            'custom' => $trigger->custom,
        ];
    }

    /**
     * Describes the resistance modifiers behind a set of links
     * @param Collection $links Links with a ResistanceModifier relationship
     * @return array[] The element, stage, cap and whether it is damage reduction of each modifier
     */
    private function describeResistances(Collection $links): array
    {
        return $links
            ->map(fn ($link) => $link->ResistanceModifier)
            ->filter(fn (?ResistanceModifier $modifier) => $modifier !== null)
            ->map(fn (ResistanceModifier $modifier) => [
                'element' => $modifier->element,
                'stage' => (int) $modifier->stage,
                'cap' => (int) $modifier->cap,
                'is_reduction' => (bool) $modifier->is_reduction,
            ])
            ->values()
            ->all();
    }
}
