import {Action, Creature, getTemplate, getTrait, Resistance} from "./state";
import {describeFormula, fillDescription} from "./variables";

/**
 * What a creature's creature templates and traits grant it, laid out as the lower half of a statblock. Each line
 * names where it comes from when hovered
 */

/** The headings actions are listed under by their type, in the order they are listed. Kept as pairs, as an object
 * would put the free actions first */
const ACTION_HEADINGS: [number, string][] = [
    [1, 'Actions'],
    [2, 'Bonus Actions'],
    [3, 'Reactions'],
    [4, 'Legendary Actions'],
    [0, 'Free Actions'],
];

const RECHARGE_LABELS: Record<number, string> = {
    0: 'does not recharge',
    1: 'per short rest',
    2: 'per long rest',
    3: 'recharges at dawn',
};

/** Something granted, along with what grants it */
interface Granted {
    text: string,
    source: string,
}

/** Formats a code such as "SLEIGHT_OF_HAND" for display, as "Sleight of hand" */
function formatCode(code: string): string {
    const words = code.replace(/_/g, ' ').toLowerCase();
    return words.charAt(0).toUpperCase() + words.slice(1);
}

/** Describes a resistance modifier, such as "fire +1", or "fire set to 2" when it sets the base resistance */
export function describeResistance(resistance: Resistance): string {
    const element = resistance.element.toLowerCase();
    if (resistance.is_base) {
        return `${element} set to ${resistance.stage}`;
    }
    return `${element} ${resistance.stage >= 0 ? '+' : '−'}${Math.abs(resistance.stage)}`;
}

/** Describes a proficiency level, such as "expertise" for 2 */
function describeProficiency(level: number): string {
    if (level === 0.5) return 'half proficient';
    if (level === 1) return 'proficient';
    if (level === 2) return 'expertise';
    return `×${level}`;
}

/** What a resistance score of 1, 2 or 3 is called */
const STRENGTHS = ['', 'lesser', 'medium', 'greater'];

/**
 * Works out the resistance of the creature to each element and lists what it resists and is vulnerable to. The base
 * resistances and the modifiers of its templates and traits are all added together, and the result is kept between -3
 * and 3. Elements that end at 0 are left out
 */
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
    for (const element of new Set(sources.map((entry) => entry.resistance.element))) {
        const own = sources.filter((entry) => entry.resistance.element === element);
        const total = own.reduce((sum, entry) => sum + entry.resistance.stage, 0);

        const score = Math.max(-3, Math.min(3, total));
        if (score !== 0) scores.push({element, score, from: [...new Set(own.map((entry) => entry.source))]});
    }

    const list = (positive: boolean): Granted[] => scores
        .filter((entry) => entry.score > 0 === positive)
        .sort((a, b) => Math.abs(b.score) - Math.abs(a.score) || a.element.localeCompare(b.element))
        .map((entry) => ({text: `${entry.element.toLowerCase()} (${STRENGTHS[Math.abs(entry.score)]})`, source: entry.from.join(', ')}));

    container.replaceChildren();
    appendProperty(container, 'Resistances', list(true));
    appendProperty(container, 'Vulnerabilities', list(false));
}

export function renderFeatures(container: HTMLElement, creature: Creature): void {
    const proficiencies: Granted[] = [];
    const modifiers: Granted[] = [];
    const resources: Granted[] = [];
    const traits: {name: string, description: string}[] = [];
    const actions: {action: Action, source: string}[] = [];

    for (const code of creature.templates) {
        const template = getTemplate(code);
        if (template === null) continue;
    }

    for (const uuid of creature.traits) {
        const trait = getTrait(uuid);
        if (trait === null) continue;
        const source = trait.name;

        if (trait.description) traits.push({name: trait.name, description: fillDescription(trait.description, creature)});
        proficiencies.push(...trait.proficiencies.map((proficiency) =>
            ({text: `${formatCode(proficiency.skill)} (${describeProficiency(proficiency.level)})`, source})));
        modifiers.push(...trait.stats.map((stat) => ({text: `${formatCode(stat.stat)} ${describeFormula(stat.formula, creature)}`, source})));
        modifiers.push(...trait.rolls.map((roll) => ({text: `${formatCode(roll.roll_type)} rolls ${describeFormula(roll.formula, creature)}`, source})));
        resources.push(...trait.resources.map((resource) =>
            ({text: `${resource.name} (${describeFormula(resource.cap_formula, creature)}, ${RECHARGE_LABELS[resource.recharge_interval] ?? 'recharges'})`, source})));
        actions.push(...trait.actions.map((action) => ({action, source})));
    }

    container.replaceChildren();

    const properties = document.createElement('dl');
    properties.className = 'statblock-properties';
    appendProperty(properties, 'Proficiencies', proficiencies);
    appendProperty(properties, 'Modifiers', modifiers);
    appendProperty(properties, 'Resources', resources);

    if (properties.childElementCount > 0) {
        container.append(createRule(), properties);
    }

    if (traits.length > 0) {
        container.appendChild(createRule());
        traits.forEach((trait) => container.appendChild(createEntry(trait.name, trait.description)));
    }

    for (const [type, heading] of ACTION_HEADINGS) {
        const ofType = actions.filter((entry) => entry.action.type === type);
        if (ofType.length === 0) continue;

        const title = document.createElement('h3');
        title.className = 'statblock-section';
        title.textContent = heading;
        container.appendChild(title);

        ofType.forEach(({action, source}) => {
            const entry = createEntry(action.name, fillDescription(action.description, creature));
            entry.title = `From ${source}`;
            container.appendChild(entry);
        });
    }

    if (container.childElementCount === 0) {
        const hint = document.createElement('p');
        hint.className = 'text-sm text-gray-400 text-center pt-4';
        hint.textContent = 'Add creature templates and traits to give this creature resistances, proficiencies, resources and actions.';
        container.appendChild(hint);
    }
}

/** Adds a line such as "Resistances fire +1, cold +1" to a statblock's properties, if anything is granted */
function appendProperty(properties: HTMLElement, label: string, granted: Granted[]): void {
    if (granted.length === 0) return;

    const row = document.createElement('div');
    const term = document.createElement('dt');
    term.textContent = label;
    const values = document.createElement('dd');

    granted.forEach((item, index) => {
        const value = document.createElement('span');
        value.textContent = item.text + (index < granted.length - 1 ? ',' : '');
        value.title = `From ${item.source}`;
        values.appendChild(value);
    });

    row.append(term, values);
    properties.appendChild(row);
}

/** Creates an entry such as "Pack Tactics. The creature has advantage..." */
function createEntry(name: string, description: string): HTMLElement {
    const entry = document.createElement('p');
    entry.className = 'statblock-entry';

    const title = document.createElement('strong');
    title.textContent = `${name}. `;
    entry.append(title, description);
    return entry;
}

function createRule(): HTMLElement {
    const rule = document.createElement('div');
    rule.className = 'statblock-rule';
    return rule;
}
