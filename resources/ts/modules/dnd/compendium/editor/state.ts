/** The state of the compendium page, as the compendium API responds with it, and which creature is open */

import {postOnce} from "../../restaurant/shared";
import {renderSidebar} from "./sidebar";
import {renderSheet} from "./sheet";
import {renderTemplateModal} from "./templates";
import {renderTraitModal} from "./traits";

//| Types

export interface Resistance {
    element: string,
    /** How many grades it shifts the resistance by, or how much damage it takes off for damage reduction */
    stage: number,
    /**
     * The grade it can't take the resistance past, from -3 for greater vulnerability to 3 for greater resistance. An
     * increase can't raise it above the cap, and a reduction can't lower it below
     */
    cap: number,
    /** Whether it takes a flat amount off the damage taken after resistance, rather than changing the resistance */
    is_reduction: boolean,
}

/** A new resistance modifier, which can raise the resistance all the way */
export function newResistance(element: string): Resistance {
    return {element, stage: 1, cap: 3, is_reduction: false};
}

/** Whether a template is a creature type: a creature has at most one major type and any number of minor ones */
export type TypeRank = 'major' | 'minor';

export interface CreatureTemplate {
    code: string,
    name: string,
    /** Null for templates that are no creature type */
    type_rank: TypeRank | null,
    resistances: Resistance[],
}

/** The rolls an effect can make */
export type RollKind = 'attack' | 'saving_throw' | 'check' | 'opposed_check';

export type EffectKind = 'damage' | 'heal' | 'condition' | 'trigger' | 'modify_roll' | 'half_damage' | RollKind;

/**
 * Something an action does: damage, healing, a condition, triggering another action, or a roll. A roll has effects of
 * its own for each of its results, which can be rolls in turn. Only the fields of its kind are used
 */
export interface EffectNode {
    kind: EffectKind,
    /** The amount of damage or healing, or the to hit of an attack */
    formula?: string,
    /**
     * The element of damage, or several to choose from, separated by commas. For a resistance change, the element it
     * is for, or empty for the element of the damage
     */
    element?: string,
    /** What a reaction changes about the roll that triggered it, such as DISADVANTAGE or DAMAGE_PERCENT */
    modifier?: string,
    /** The percentage of damage a reaction takes off, or the stages it changes a resistance by */
    amount?: number | null,
    condition?: string,
    /** How long the condition lasts, as one of the condition durations */
    duration?: number,
    /** How many rounds, minutes or hours the condition lasts, for durations that are counted */
    duration_amount?: number | null,
    /** The uuid of the triggered action, or the key of an action of the trait being edited that is not saved yet */
    action?: string,
    /** The name of an attack or saving throw, which falls back to the name of the action */
    name?: string,
    /** Separated by commas */
    tags?: string,
    dc_formula?: string,
    /** The stat a saving throw is made with */
    stat?: string,
    check?: string,
    initiator_check_formula?: string,
    opposer_check_formula?: string,
    /** The effects of a roll for each of its results, by result type */
    results?: Record<string, EffectNode[]>,
}

export interface Action {
    uuid: string,
    name: string,
    /** 0 = free action, 1 = action, 2 = bonus action, 3 = reaction, 4 = legendary action */
    type: number,
    description: string,
    /** How often it can be used: 0 = unlimited, 1 = per short rest, 2 = per long rest, 3 = recharges on a roll */
    limit_type: number,
    /** How many times it can be used per rest, as a formula, for limits per rest */
    limit_uses: string | null,
    /** The range of the die that recharges it, and the sides of that die, for actions that recharge */
    recharge_min: number | null,
    recharge_max: number | null,
    recharge_die: number | null,
    /** How many of the creature's legendary actions it spends, for legendary actions */
    legendary_cost: number,
    effects: EffectNode[],
    /** The resources it spends, without which it can't be used */
    costs: Cost[],
    /** What triggers the action, which only reactions have */
    trigger: ReactionTrigger | null,
}

/** What triggers a reaction */
export interface ReactionTrigger {
    /** What happens, such as HIT, or CUSTOM for a condition of its own that is triggered by hand */
    event: string,
    /** What narrows the event down, such as "melee", "athletics" or the code of an element or condition */
    tag: string | null,
    /** Who it happens to: SELF, ALLY or ENEMY */
    target: string,
    /** How far away it can happen, in feet, or null for any distance */
    range_ft: number | null,
    /** When during the roll the reaction happens: BEFORE_ROLL, AFTER_ROLL or AFTER_RESULT */
    timing: string | null,
    /** The condition written out, for triggers that are triggered by hand */
    custom: string | null,
}

/** An event that can trigger a reaction, with how it reads after who it happens to */
export interface ReactionEvent {
    label: string,
    /** What the tag narrows the event down by, if it can be narrowed down */
    tag: 'text' | 'element' | 'condition' | null,
    /** Whether the moment during the roll can be chosen */
    timed: boolean,
}

export interface ReactionTriggerOptions {
    events: Record<string, ReactionEvent>,
    targets: string[],
    timings: string[],
}

/** A resource an action spends: the code of the resource, and a formula of how much of it is spent */
export interface Cost {
    resource: string,
    formula: string,
}

/**
 * A resource a trait gives, or a resource given by another trait that it increases. Resources are shared by their code,
 * so traits that give a resource of the same name give the same resource, and their caps are added together
 */
export interface TraitResource {
    /** Made from the name by the server, so a resource that isn't saved yet has none */
    code?: string,
    name: string,
    /** What the cap comes to, or how much it is increased by */
    cap_formula: string,
    /** 0 = never, 1 = short rest, 2 = long rest, 3 = dawn. Belongs to the resource, so an increase leaves it as it is */
    recharge_interval: number,
    /** Whether it increases a resource given by another trait, which does nothing for creatures without that trait */
    increase: boolean,
}

/**
 * Whether a variable of a trait is given a value by each creature the trait is added to, such as the damage dice of a
 * bite, or asked for each time the trait is used
 */
export type TraitVariableType = 'set' | 'prompt';

/** A variable of a trait, which the formulas and descriptions of the trait can use by its code */
export interface TraitVariable {
    type: TraitVariableType,
    /** Such as "Bite damage" */
    name: string,
    /** Such as BITE_DAMAGE */
    code: string,
}

export interface Trait {
    uuid: string,
    name: string,
    description: string | null,
    /** The creature the trait is unique to, or null for a trait any creature can have */
    statblock_uuid: string | null,
    variables: TraitVariable[],
    stats: {stat: string, formula: string}[],
    rolls: {roll_type: string, formula: string}[],
    /** 0.5 for half proficient, 1 for proficient and 2 for expertise */
    proficiencies: {skill: string, level: number}[],
    actions: Action[],
    resources: TraitResource[],
    resistances: Resistance[],
}

export interface Creature {
    uuid: string,
    name: string,
    base_size: number,
    /** A formula, such as 10+DEX */
    base_ac: string,
    base_hp: number,
    temp_hp: number,
    proficiency_bonus: number,
    /** How many legendary actions it can take between its turns, regained at the start of its turn */
    legendary_actions: number,
    base_strength: number,
    base_dexterity: number,
    base_constitution: number,
    base_intelligence: number,
    base_wisdom: number,
    base_charisma: number,
    /** Saving throw proficiency: 0 for none, 0.5 for half proficient, 1 for proficient and 2 for expertise */
    save_strength: number,
    save_dexterity: number,
    save_constitution: number,
    save_intelligence: number,
    save_wisdom: number,
    save_charisma: number,
    base_walk_speed: number,
    base_swim_speed: number | null,
    base_climb_speed: number | null,
    base_fly_speed: number | null,
    base_burrow_speed: number | null,
    /** The codes of its creature templates */
    templates: string[],
    /** The uuids of its traits */
    traits: string[],
    /** The values it gives the set variables of its traits, by the uuid of the trait and then the code of the variable */
    trait_values: Record<string, Record<string, string>>,
    /** In the order they are listed */
    dcs: Dc[],
    /**
     * The values of the set variables of the trait that is being read out, which only a creature as its trait sees it
     * has, by their code
     */
    scope?: Record<string, string>,
}

/** A DC of a creature, such as the DC of its wizard spells, which formulas use as a variable by its code */
export interface Dc {
    /** Such as "Spell save (wizard)" */
    name: string,
    /** Such as SPELL_SAVE_WIZARD */
    code: string,
    formula: string,
}

export interface Variable {
    /** The names it can be written as, the first being the usual one */
    names: string[],
    group: string,
    description: string,
    kind: 'field' | 'modifier' | 'save' | 'text' | 'formula',
    /** The field of the creature it is worked out from */
    field: string,
}

export interface Compendium {
    creatures: Creature[],
    templates: CreatureTemplate[],
    traits: Trait[],
}

//| State

export const state = {
    apiUrl: '',
    /** The size names by their step from medium */
    sizes: {} as Record<string, string>,
    /** The codes of the elements resistances can be for */
    elements: [] as string[],
    /** The codes of the conditions effects can give */
    conditions: [] as string[],
    reactionTriggers: {events: {}, targets: [], timings: []} as ReactionTriggerOptions,
    /** The variables formulas and descriptions can use */
    variables: [] as Variable[],
    compendium: {creatures: [], templates: [], traits: []} as Compendium,
    /** The uuid of the open creature */
    selected: null as string | null,
};

export function getCreature(uuid: string | null): Creature | null {
    return state.compendium.creatures.find((creature) => creature.uuid === uuid) ?? null;
}

export function getTemplate(code: string): CreatureTemplate | null {
    return state.compendium.templates.find((template) => template.code === code) ?? null;
}

export function getTrait(uuid: string): Trait | null {
    return state.compendium.traits.find((trait) => trait.uuid === uuid) ?? null;
}

/** Whether a trait shows up in lists, which a unique trait only does while its own creature is open */
export function isListed(trait: Trait): boolean {
    return trait.statblock_uuid === null || trait.statblock_uuid === state.selected;
}

/** Gets a creature's templates that have the given rank, or the ones that are no type for null, in the order it has them */
export function getTemplatesOfRank(creature: Creature, rank: TypeRank | null): CreatureTemplate[] {
    return creature.templates
        .map((code) => getTemplate(code))
        .filter((template): template is CreatureTemplate => template !== null && template.type_rank === rank);
}

/** Describes a creature's types, such as "undead (aquatic, shapechanger)", or "creature" without a major type */
export function describeType(creature: Creature): string {
    const major = getTemplatesOfRank(creature, 'major')[0]?.name.toLowerCase() ?? 'creature';
    const minors = getTemplatesOfRank(creature, 'minor').map((template) => template.name.toLowerCase());
    return minors.length > 0 ? `${major} (${minors.join(', ')})` : major;
}

/** The class that makes a template look like what it is: a major type, a minor type or no type */
export function rankClass(rank: TypeRank | null): string {
    return `rank-${rank ?? 'none'}`;
}

export function setCompendium(data: Compendium): void {
    state.compendium = data;
    if (getCreature(state.selected) === null) {
        state.selected = null;
    }

    renderSidebar();
    renderSheet();
    renderTemplateModal();
    renderTraitModal();
}

/**
 * Posts to a compendium endpoint and shows the updated compendium it returns
 * @return The response data, or null when the request failed
 */
export async function postCompendium(url: string, data: FormData | string = new FormData()): Promise<any | null> {
    try {
        const response = await postOnce(url, data);
        if (!response?.ok) return null;

        response.announce();
        setCompendium(response.data.compendium);
        return response.data;
    } catch {
        // The error has already been shown to the user
        return null;
    }
}
