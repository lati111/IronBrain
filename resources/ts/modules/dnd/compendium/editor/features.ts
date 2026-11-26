/**
 * What a creature's creature templates and traits grant it, laid out as the lower half of a statblock. Each line names
 * where it comes from when hovered
 */

import {Action, Creature, getTemplate, getTrait, Resistance} from "./state";
import {create, formatCode} from "./dom";
import {describeFormula, fillDescription, inTrait, missingValues, richText} from "./variables";
import {describeEffects} from "./effects";
import {capFormula, creatureResources, describeCosts, missingResources} from "./resources";
import {describeTrigger} from "./triggers";
import {openTraitModal} from "./traits";
import {describeLegendaryCost, describeUsage, LEGENDARY} from "./usage";

const REACTION = 3;

/** The heading each action type is listed under */
const ACTION_HEADINGS = new Map<number, string>([
    [1, 'Actions'],
    [2, 'Bonus Actions'],
    [3, 'Reactions'],
    [4, 'Legendary Actions'],
    [0, 'Free Actions'],
]);

/** The action types that share a row of the statblock: actions on their own, then two halves each */
const ACTION_ROWS: number[][] = [
    [1],
    [2, 3],
    [4, 0],
];

const RECHARGE_LABELS: Record<number, string> = {
    0: 'does not recharge',
    1: 'per short rest',
    2: 'per long rest',
    3: 'recharges at dawn',
};

/** What a resistance grade of 1, 2 or 3 is called */
const STRENGTHS = ['', 'lesser', 'medium', 'greater'];

/** Something granted, along with what grants it */
interface Granted {
    text: string,
    source: string,
}

interface GrantedAction {
    action: Action,
    source: string,
    /** The trait the action belongs to */
    uuid: string,
}

function unique<T>(values: T[]): T[] {
    return [...new Set(values)];
}

//| Resistances

/** Names a grade of resistance, such as "medium" for 2 or "lesser vulnerability" for -1 */
function describeGrade(grade: number): string {
    if (grade === 0) return 'neutral';
    const strength = STRENGTHS[Math.min(3, Math.abs(grade))];
    return grade > 0 ? strength : `${strength} vulnerability`;
}

/** Describes the cap of a modifier by the way its stage goes, such as "Up to greater" or "Down to medium" */
export function describeCap(cap: number, stage: number): string {
    return `${stage < 0 ? 'Down' : 'Up'} to ${describeGrade(cap)}`;
}

/** Describes a resistance modifier, such as "fire +1 (up to medium)", or "fire damage taken −3" for damage reduction */
export function describeResistance(resistance: Resistance): string {
    const element = resistance.element.toLowerCase();
    const size = Math.abs(resistance.stage);
    if (resistance.is_reduction) {
        return `${element} damage taken ${resistance.stage >= 0 ? '−' : '+'}${size}`;
    }

    const cap = describeCap(resistance.cap, resistance.stage).toLowerCase();
    return `${element} ${resistance.stage >= 0 ? '+' : '−'}${size} (${cap})`;
}

/**
 * Works out a resistance grade from its modifiers. Increases go first and reductions after, each only while the grade
 * hasn't passed its cap and never taking it past. The loosest caps go last, so the order of the modifiers doesn't matter
 */
function calculateResistance(modifiers: Resistance[]): number {
    let grade = 0;

    const increases = modifiers.filter((modifier) => modifier.stage > 0).sort((a, b) => a.cap - b.cap);
    for (const modifier of increases) {
        if (grade < modifier.cap) grade = Math.min(grade + modifier.stage, modifier.cap);
    }

    const reductions = modifiers.filter((modifier) => modifier.stage < 0).sort((a, b) => b.cap - a.cap);
    for (const modifier of reductions) {
        if (grade > modifier.cap) grade = Math.max(grade + modifier.stage, modifier.cap);
    }

    return Math.max(-3, Math.min(3, grade));
}

/** Lists what a creature resists, is vulnerable to and takes less damage of. Elements that end at neutral are left out */
export function renderResistances(container: HTMLElement, creature: Creature): void {
    const sources: {resistance: Resistance, source: string}[] = [];
    for (const code of creature.templates) {
        const template = getTemplate(code);
        template?.resistances.forEach((resistance) => sources.push({resistance, source: template.name}));
    }
    for (const uuid of creature.traits) {
        const trait = getTrait(uuid);
        trait?.resistances.forEach((resistance) => sources.push({resistance, source: trait.name}));
    }

    const scores: {element: string, score: number, from: string[]}[] = [];
    const reductions: Granted[] = [];
    for (const element of unique(sources.map((entry) => entry.resistance.element)).sort()) {
        const ofElement = sources.filter((entry) => entry.resistance.element === element);

        const grading = ofElement.filter((entry) => !entry.resistance.is_reduction);
        const score = calculateResistance(grading.map((entry) => entry.resistance));
        if (score !== 0) scores.push({element, score, from: unique(grading.map((entry) => entry.source))});

        // Damage reduction is a flat amount taken off the damage after resistance, so all of it adds up
        const reducing = ofElement.filter((entry) => entry.resistance.is_reduction);
        const amount = reducing.reduce((sum, entry) => sum + entry.resistance.stage, 0);
        if (amount !== 0) {
            reductions.push({
                text: `${element.toLowerCase()} ${amount > 0 ? amount : `+${-amount}`}`,
                source: unique(reducing.map((entry) => entry.source)).join(', '),
            });
        }
    }

    const listScores = (positive: boolean): Granted[] => scores
        .filter((entry) => entry.score > 0 === positive)
        .sort((a, b) => Math.abs(b.score) - Math.abs(a.score) || a.element.localeCompare(b.element))
        .map((entry) => ({
            text: `${entry.element.toLowerCase()} (${STRENGTHS[Math.abs(entry.score)]})`,
            source: entry.from.join(', '),
        }));

    container.replaceChildren();
    appendProperty(container, 'Resistances', listScores(true));
    appendProperty(container, 'Vulnerabilities', listScores(false));
    appendProperty(container, 'Damage Reduction', reductions);
}

//| Features

/** Describes a proficiency level, such as "expertise" for 2 */
function describeProficiency(level: number): string {
    if (level === 0.5) return 'half proficient';
    if (level === 1) return 'proficient';
    if (level === 2) return 'expertise';
    return `×${level}`;
}

/** Lays out the properties, traits and actions a creature's traits give it */
export function renderFeatures(container: HTMLElement, creature: Creature): void {
    const proficiencies: Granted[] = [];
    const modifiers: Granted[] = [];
    const traits: {uuid: string, name: string, description: string}[] = [];
    const actions: GrantedAction[] = [];

    for (const uuid of creature.traits) {
        const trait = getTrait(uuid);
        if (trait === null) continue;
        const source = trait.name;
        const scoped = inTrait(creature, uuid);

        if (trait.description) {
            traits.push({uuid, name: trait.name, description: fillDescription(trait.description, scoped)});
        }
        for (const {skill, level} of trait.proficiencies) {
            proficiencies.push({text: `${formatCode(skill)} (${describeProficiency(level)})`, source});
        }
        for (const {stat, formula} of trait.stats) {
            modifiers.push({text: `${formatCode(stat)} ${describeFormula(formula, scoped)}`, source});
        }
        for (const {roll_type, formula} of trait.rolls) {
            modifiers.push({text: `${formatCode(roll_type)} rolls ${describeFormula(formula, scoped)}`, source});
        }
        actions.push(...trait.actions.map((action) => ({action, source, uuid})));
    }

    // Resources given by several traits, or increased by them, are listed once with their caps added up
    const resources: Granted[] = [...creatureResources(creature).values()].map((resource) => {
        const recharge = RECHARGE_LABELS[resource.recharge_interval] ?? 'recharges';
        return {
            text: `${resource.name} (${describeFormula(capFormula(resource), creature)}, ${recharge})`,
            source: resource.parts.map((part) => part.increase ? `${part.source} (increase)` : part.source).join(', '),
        };
    });

    container.replaceChildren();

    const properties = create('dl', 'statblock-properties');
    appendProperty(properties, 'Proficiencies', proficiencies);
    appendProperty(properties, 'Modifiers', modifiers);
    appendProperty(properties, 'Resources', resources);
    if (properties.childElementCount > 0) {
        container.append(createRule(), properties);
    }

    if (traits.length > 0) {
        container.appendChild(createRule());
        for (const trait of traits) {
            const entry = createEntry(trait.name, trait.description);
            linkToTrait(entry, trait.uuid);
            markMissingValues(entry, trait.uuid, creature);
            container.appendChild(entry);
        }
    }

    const grid = createActionGrid(actions, creature);
    if (grid.childElementCount > 0) container.appendChild(grid);

    if (container.childElementCount === 0) {
        container.appendChild(create('p', 'text-sm text-gray-400 text-center pt-4',
            'Add creature templates and traits to give this creature resistances, proficiencies, resources and actions.'));
    }
}

//| Actions

/** Lays the actions out in rows of columns by their type. Columns without actions are left out for the others to fill */
function createActionGrid(actions: GrantedAction[], creature: Creature): HTMLElement {
    const grid = create('div', 'statblock-actions');
    for (const row of ACTION_ROWS) {
        const columns = row
            .filter((type) => actions.some((entry) => entry.action.type === type))
            .map((type) => {
                const column = create('div', 'statblock-action-column');
                column.appendChild(create('h3', 'statblock-section', ACTION_HEADINGS.get(type)!));
                actions
                    .filter((entry) => entry.action.type === type)
                    .forEach((entry) => column.appendChild(createActionEntry(entry, creature)));
                return column;
            });

        if (columns.length === 1) columns[0].classList.add('statblock-action-column-full');
        grid.append(...columns);
    }
    return grid;
}

function createActionEntry({action, source, uuid}: GrantedAction, creature: Creature): HTMLElement {
    const scoped = inTrait(creature, uuid);
    const costs = describeCosts(action, scoped);
    const notes = [describeLegendaryCost(action), describeUsage(action, scoped), costs === '' ? '' : `costs ${costs}`]
        .filter((note) => note !== '');
    const name = notes.length === 0 ? action.name : `${action.name} (${notes.join(', ')})`;

    // A written description says it all, so what is read out from the trigger and effects is only shown without one.
    // A reaction says what triggers it first, as a statblock does
    let description = fillDescription(action.description ?? '', scoped).trim();
    if (description === '') {
        const trigger = action.type === REACTION && action.trigger ? describeTrigger(action.trigger) : '';
        description = [trigger, describeEffects(action.effects, scoped)].filter((text) => text !== '').join(' ');
    }

    const entry = createEntry(name, description);
    entry.title = `From ${source}`;
    linkToTrait(entry, uuid);
    markMissingValues(entry, uuid, creature);

    const missing = missingResources(action, creature);
    if (missing.length > 0) {
        entry.title = `From ${source}. Can't be used, as none of its traits give it ${missing.join(' or ')}`;
        markUnusable(entry, ` Unusable without ${missing.join(' and ')}.`);
    }

    const cost = action.legendary_cost ?? 1;
    if (action.type === LEGENDARY && (creature.legendary_actions ?? 0) < cost) {
        markUnusable(entry, ` Unusable with fewer than ${cost} legendary action${cost === 1 ? '' : 's'}.`);
    }

    return entry;
}

function markUnusable(entry: HTMLElement, reason: string): void {
    entry.classList.add('statblock-entry-unusable');
    entry.appendChild(create('span', 'statblock-entry-missing', reason));
}

/** Points out the set variables of the trait an entry comes from that the creature hasn't given a value yet */
function markMissingValues(entry: HTMLElement, uuid: string, creature: Creature): void {
    const trait = getTrait(uuid);
    const missing = trait === null ? [] : missingValues(trait, creature).map((variable) => variable.name);
    if (missing.length === 0) return;

    entry.appendChild(create('span', 'statblock-entry-missing', ` Needs a value for ${missing.join(' and ')}.`));
}

//| Elements

/** Adds a line such as "Resistances fire +1, cold +1" to a statblock's properties, if anything is granted */
function appendProperty(properties: HTMLElement, label: string, granted: Granted[]): void {
    if (granted.length === 0) return;

    const values = document.createElement('dd');
    granted.forEach((item, index) => {
        const value = document.createElement('span');
        value.append(...richText(item.text + (index < granted.length - 1 ? ',' : '')));
        value.title = `From ${item.source}`;
        values.appendChild(value);
    });

    const term = document.createElement('dt');
    term.textContent = label;

    const row = document.createElement('div');
    row.append(term, values);
    properties.appendChild(row);
}

/** Makes an entry open the trait it comes from when clicked, unless text is being selected in it */
function linkToTrait(entry: HTMLElement, uuid: string): void {
    entry.classList.add('statblock-entry-link');
    entry.addEventListener('click', () => {
        if (window.getSelection()?.toString()) return;
        openTraitModal(uuid);
    });
}

/** Creates an entry such as "Pack Tactics. The creature has advantage..." */
function createEntry(name: string, description: string): HTMLElement {
    const title = document.createElement('strong');
    title.append(...richText(`${name}. `));

    const entry = create('p', 'statblock-entry');
    entry.append(title, ...richText(description));
    return entry;
}

function createRule(): HTMLElement {
    return create('div', 'statblock-rule');
}
