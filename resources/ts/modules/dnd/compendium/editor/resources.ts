import {Action, Creature, getTrait, isListed, state, TraitResource} from "./state";
import {describeFormula, fillValues, inTrait} from "./variables";

/**
 * The resources of creatures, such as ki points or spell slots. A creature has a resource when one of its traits gives
 * it, and other traits can increase it. Actions can spend resources, and can't be used without them
 */

/** A resource as a creature has it, with what its cap is made up of */
export interface CreatureResource {
    code: string,
    name: string,
    recharge_interval: number,
    /** The formulas that are added together for its cap, along with the trait each is from */
    parts: {formula: string, source: string, increase: boolean}[],
}

/** Makes the code of a resource from its name, as the server does, so "Ki points" becomes KI_POINTS */
export function resourceCode(name: string): string {
    return name
        .normalize('NFKD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '_')
        .replace(/^_+|_+$/g, '')
        .toUpperCase();
}

/** The code of a resource, which resources named since they were last saved don't have yet */
export function codeOfResource(resource: TraitResource): string {
    return resource.code ?? resourceCode(resource.name);
}

/**
 * The resources that traits give, by their code, to choose from when increasing or spending one
 * @param extra Resources of a trait being edited, which aren't saved yet
 */
export function knownResources(extra: TraitResource[] = []): Map<string, string> {
    const known = new Map<string, string>();
    const given = [...state.compendium.traits.filter(isListed).flatMap((trait) => trait.resources), ...extra]
        .filter((resource) => !resource.increase && resource.name.trim() !== '');
    for (const resource of given) {
        const code = codeOfResource(resource);
        if (code !== '' && !known.has(code)) known.set(code, resource.name.trim());
    }
    return new Map([...known].sort((a, b) => a[1].localeCompare(b[1])));
}

/** Gets the name of a resource by its code, falling back to the code made readable */
export function resourceName(code: string, extra: TraitResource[] = []): string {
    return knownResources(extra).get(code) ?? code.replace(/_/g, ' ').toLowerCase();
}

/**
 * Works out the resources a creature has from its traits. Increases only count for resources a trait of the creature
 * gives, as there is nothing to increase otherwise
 */
export function creatureResources(creature: Creature): Map<string, CreatureResource> {
    const resources = new Map<string, CreatureResource>();
    const increases: {code: string, formula: string, source: string}[] = [];

    for (const uuid of creature.traits) {
        const trait = getTrait(uuid);
        if (trait === null) continue;
        // The caps are added up with those of other traits, so the values of this trait are filled in first
        const scoped = inTrait(creature, uuid)!;

        for (const resource of trait.resources) {
            const code = codeOfResource(resource);
            const formula = fillValues(resource.cap_formula, scoped);
            if (resource.increase) {
                increases.push({code, formula, source: trait.name});
                continue;
            }

            if (!resources.has(code)) {
                resources.set(code, {code, name: resource.name, recharge_interval: resource.recharge_interval, parts: []});
            }
            resources.get(code)!.parts.push({formula, source: trait.name, increase: false});
        }
    }

    for (const increase of increases) {
        resources.get(increase.code)?.parts.push({formula: increase.formula, source: increase.source, increase: true});
    }
    return resources;
}

/** The formula of the cap of a resource, which adds up what each trait gives and increases it by */
export function capFormula(resource: CreatureResource): string {
    const parts = resource.parts.map((part) => part.formula.replace(/[<>]/g, '').trim()).filter((formula) => formula !== '');
    if (parts.length <= 1) return parts[0] ?? '0';

    // Formulas that are more than one value are bracketed, so they are added up as a whole
    return parts
        .map((formula) => /^[+-]?[^+\-]*$/.test(formula) ? formula.replace(/^\+/, '') : `(${formula})`)
        .join('+');
}

/** Describes what an action costs, such as "1 ki point and 2 sorcery points", with amounts worked out for a creature */
export function describeCosts(action: Action, creature: Creature | null): string {
    return (action.costs ?? [])
        .map((cost) => `${describeFormula(cost.formula, creature)} ${resourceName(cost.resource)}`)
        .join(' and ');
}

/** Gets the names of the resources an action spends that a creature doesn't have, without which it can't use it */
export function missingResources(action: Action, creature: Creature): string[] {
    const owned = creatureResources(creature);
    return (action.costs ?? [])
        .filter((cost) => !owned.has(cost.resource))
        .map((cost) => resourceName(cost.resource));
}
