/**
 * Variables in the formulas and descriptions of traits, written between angle brackets such as <CON+PROF>. They take
 * the value of the creature that has the trait, and the variables that exist are listed by the server. A trait can
 * have variables of its own as well, whose values are set by the creature or asked for when the trait is used
 */

import {Creature, getTrait, state, Trait, TraitVariable, Variable} from "./state";
import {create} from "./dom";

const ABILITY_BASE = 10;

function findVariable(name: string): Variable | null {
    const code = name.toUpperCase();
    return state.variables.find((variable) => variable.names.includes(code)) ?? null;
}

function getModifier(score: number): number {
    return Math.floor((score - ABILITY_BASE) / 2);
}

/**
 * The DCs of creatures that are being worked out, so a DC whose formula uses itself, directly or through another DC,
 * can't be worked out rather than going round in circles
 */
const resolving = new Set<string>();

/**
 * Gets the value of a DC of a creature by its code, which is what its formula comes to
 * @return Undefined when the creature has no DC by the code, or null when its formula can't be worked out
 */
function resolveDc(name: string, creature: Creature): number | null | undefined {
    const code = name.toUpperCase();
    const dc = (creature.dcs ?? []).find((other) => other.code === code);
    if (dc === undefined) return undefined;

    const key = `${creature.uuid}:${code}`;
    if (resolving.has(key)) return null;

    resolving.add(key);
    try {
        return evaluate(dc.formula, creature);
    } finally {
        resolving.delete(key);
    }
}

/**
 * Works out a field of a creature that holds a formula, such as its armor class. A formula that uses itself can't be
 * worked out
 */
export function resolveFormula(field: string, creature: Creature): number | null {
    const key = `${creature.uuid}:${field}`;
    if (resolving.has(key)) return null;

    resolving.add(key);
    try {
        return evaluate(String(creature[field as keyof Creature] ?? ''), creature);
    } finally {
        resolving.delete(key);
    }
}

/** Gets the value of a variable for a creature, or null when no variable has the name */
function resolve(name: string, creature: Creature): number | null {
    const variable = findVariable(name);
    if (variable === null) {
        // The creature's own DCs are variables as well
        return resolveDc(name, creature) ?? null;
    }
    if (variable.kind === 'text') return null;
    if (variable.kind === 'formula') return resolveFormula(variable.field, creature);

    const value = (creature[variable.field as keyof Creature] as number | null) ?? 0;
    switch (variable.kind) {
        case 'modifier':
            return getModifier(value);
        case 'save': {
            const level = creature[`save_${variable.field.slice('base_'.length)}` as keyof Creature] as number;
            return getModifier(value) + Math.floor(level * creature.proficiency_bonus);
        }
        default:
            return value;
    }
}

/** Works out a sum of numbers and variables, or returns null when it can't be worked out */
export function evaluate(expression: string, creature: Creature): number | null {
    const tokens = expression.replace(/[<>]/g, ' ').match(/\d+(?:\.\d+)?|[A-Za-z_][A-Za-z_0-9]*|\S/g) ?? [];
    let position = 0;
    let failed = false;

    // Sums of products of values, where a value is a number, a variable, a bracketed sum, or any of them with a sign
    const parseSum = (): number => {
        let total = parseProduct();
        while (tokens[position] === '+' || tokens[position] === '-') {
            const sign = tokens[position++];
            const next = parseProduct();
            total = sign === '+' ? total + next : total - next;
        }
        return total;
    };

    const parseProduct = (): number => {
        let total = parseValue();
        while (tokens[position] === '*' || tokens[position] === '/') {
            const sign = tokens[position++];
            const next = parseValue();
            if (sign === '/' && next === 0) failed = true;
            total = sign === '*' ? total * next : total / next;
        }
        return total;
    };

    const parseValue = (): number => {
        const token = tokens[position++];
        if (token === undefined) {
            failed = true;
            return 0;
        }
        if (token === '+') return parseValue();
        if (token === '-') return -parseValue();
        if (token === '(') {
            const total = parseSum();
            if (tokens[position++] !== ')') failed = true;
            return total;
        }
        if (/^\d/.test(token)) return Number(token);

        const value = /^[A-Za-z_]/.test(token) ? resolve(token, creature) : null;
        if (value === null) failed = true;
        return value ?? 0;
    };

    if (tokens.length === 0) return null;
    const result = parseSum();
    return failed || position < tokens.length || !Number.isFinite(result) ? null : result;
}

function format(value: number): string {
    return String(Math.round(value * 100) / 100);
}

//| Trait variables

/**
 * Gets a creature as one of its traits sees it, which fills in the set variables of the trait with the values the
 * creature gives them
 */
export function inTrait(creature: Creature | null, uuid: string | null): Creature | null {
    const trait = uuid === null ? null : getTrait(uuid);
    if (creature === null || trait === null) return creature;

    const values = creature.trait_values?.[trait.uuid] ?? {};
    const scope = Object.fromEntries(trait.variables
        .filter((variable) => variable.type === 'set' && (values[variable.code] ?? '').trim() !== '')
        .map((variable) => [variable.code, values[variable.code].trim()]));
    return {...creature, scope};
}

/** Gets the set variables of a trait that a creature with it hasn't given a value yet */
export function missingValues(trait: Trait, creature: Creature): TraitVariable[] {
    const values = creature.trait_values?.[trait.uuid] ?? {};
    return trait.variables.filter((variable) => variable.type === 'set' && (values[variable.code] ?? '').trim() === '');
}

/**
 * Puts the values of the set variables of a trait in place of the variables, so BITE_DAMAGE+STR becomes 1d8+STR. A
 * value of more than one term is bracketed, so it is worked out as a whole
 */
export function fillValues(formula: string, creature: Creature): string {
    const scope = creature.scope ?? {};
    // A word after a digit is a die, such as the d6 in 2d6, rather than a variable
    return formula.replace(/(?<![A-Za-z0-9_])[A-Za-z_][A-Za-z_0-9]*/g, (word) => {
        const value = scope[word.toUpperCase()];
        if (value === undefined) return word;
        return /^[-+]?[^-+*/]*$/.test(value) ? value : `(${value})`;
    });
}

//| Calculated values

/**
 * Calculated values are marked in the text they are part of, with the formula behind them, so the text can still be
 * put together as a string. richText turns the marks into bold values that show their formula when hovered
 */
const CALC_START = String.fromCharCode(0xE000);
const CALC_SPLIT = String.fromCharCode(0xE001);
const CALC_END = String.fromCharCode(0xE002);
const CALCULATED = new RegExp(`${CALC_START}([^${CALC_SPLIT}]*)${CALC_SPLIT}([^${CALC_END}]*)${CALC_END}`, 'g');

/** Marks a value as calculated from a formula */
function calculated(value: string, formula: string): string {
    return `${CALC_START}${value}${CALC_SPLIT}${formula}${CALC_END}`;
}

/** Turns text with calculated values into nodes, the values bold with their formula shown when hovered */
export function richText(text: string): (string | Node)[] {
    const nodes: (string | Node)[] = [];
    let last = 0;
    for (const match of text.matchAll(CALCULATED)) {
        if (match.index! > last) nodes.push(text.slice(last, match.index));

        const value = create('strong', 'calculated', match[1]);
        value.title = match[2];
        nodes.push(value);
        last = match.index! + match[0].length;
    }
    if (last < text.length) nodes.push(text.slice(last));
    return nodes;
}

/** Gets text with calculated values as plain text, showing only the values */
export function plainText(text: string): string {
    return text.replace(CALCULATED, '$1');
}

/** Fills in the variables of a description, so "<CON+PROF> charges" becomes "4 charges" with the 4 marked calculated */
export function fillDescription(text: string, creature: Creature | null): string {
    if (creature === null) return text;

    return text.replace(/<([^<>]+)>/g, (token, expression: string) => {
        const named = findVariable(expression.trim());
        if (named?.kind === 'text') return String(creature[named.field as keyof Creature] ?? '');

        // A value that can't be worked out, such as a die, is still filled in
        const filled = fillValues(expression, creature).trim();
        const value = evaluate(filled, creature);
        if (value === null) return filled === expression.trim() ? token : calculated(filled, expression.trim());

        const plain = /^\s*\d+(\.\d+)?\s*$/.test(expression);
        return plain ? format(value) : calculated(format(value), expression.trim());
    });
}

/** Describes a formula by what it comes to, so "<CON>+<PROF>" becomes 4, calculated from CON+PROF */
export function describeFormula(formula: string, creature: Creature | null): string {
    const written = formula.replace(/[<>]/g, '').trim();
    if (creature === null) return formula;

    // A value that can't be worked out, such as a die, is still filled in
    const filled = fillValues(written, creature);
    const value = evaluate(filled, creature);
    if (value === null) return filled === written ? written : calculated(filled, written);
    if (/^[-+]?\s*\d+(\.\d+)?$/.test(written)) return written;

    // A formula that starts with a plus adds something, which the sign shows
    const sign = written.startsWith('+') && value >= 0 ? '+' : '';
    return calculated(`${sign}${format(value)}`, written);
}

//| Autofill

/**
 * The DCs creatures have, to suggest as variables. Traits are shared between creatures, so the DCs of every creature
 * are suggested, each code once, with the open creature's first
 */
export function knownDcs(): {name: string, description: string}[] {
    const isOpen = (uuid: string) => Number(uuid === state.selected);
    const creatures = [...state.compendium.creatures].sort((a, b) => isOpen(b.uuid) - isOpen(a.uuid));

    const found = new Map<string, string[]>();
    for (const creature of creatures) {
        for (const dc of creature.dcs ?? []) {
            if (!found.has(dc.code)) found.set(dc.code, []);
            found.get(dc.code)!.push(creature.uuid === state.selected ? dc.name : `${dc.name} of ${creature.name}`);
        }
    }

    return Array.from(found, ([name, descriptions]) => {
        const more = descriptions.length > 2 ? ', ...' : '';
        return {name, description: `DC: ${descriptions.slice(0, 2).join(', ')}${more}`};
    });
}

/** The variables of the trait being edited, which only its own formulas and descriptions can use */
let traitVariables: TraitVariable[] = [];

/** Suggests the variables of the trait being edited as well, which are kept up as they are edited */
export function suggestTraitVariables(variables: TraitVariable[]): void {
    traitVariables = variables;
}

/** What is being typed as a variable ahead of the caret: the fragment of the name, and where it starts */
const TYPING = /<[^<>]*?([A-Za-z_]*)$/;
/** In formulas variables need no brackets, so any word is one. A letter after a digit is a die, such as the d in 2d6 */
const TYPING_FORMULA = /(?:^|[^A-Za-z0-9_])([A-Za-z_][A-Za-z_0-9]*)$/;
const MAX_OPTIONS = 8;

let optionList: HTMLUListElement | null = null;

function getOptionList(): HTMLUListElement {
    if (optionList === null) {
        optionList = create('ul', 'variable-options hidden');
        document.body.appendChild(optionList);
    }
    return optionList;
}

/**
 * Suggests variables while one is being typed, completed with Enter or Tab. In text, variables are typed after a "<".
 * In formulas, which are all numbers and variables, any word is taken as a variable being typed
 * @param field The field to suggest variables in
 * @param formula Whether the field holds a formula
 */
export function attachAutofill(field: HTMLInputElement | HTMLTextAreaElement, formula = false): void {
    const typing = formula ? TYPING_FORMULA : TYPING;
    let matches: string[] = [];
    let active = 0;

    const hide = () => {
        getOptionList().classList.add('hidden');
        matches = [];
    };

    const accept = (name: string) => {
        const caret = field.selectionStart ?? field.value.length;
        const before = field.value.slice(0, caret);
        const fragment = typing.exec(before)?.[1] ?? '';
        const start = caret - fragment.length;

        // The bracket is closed unless it already is or there is none, and the caret goes after it
        const after = field.value.slice(caret);
        const bracketed = !formula || /<[^<>]*$/.test(field.value.slice(0, start));
        const insert = !bracketed || after.startsWith('>') ? name : `${name}>`;
        field.value = field.value.slice(0, start) + insert + after;
        const end = start + name.length + (bracketed ? 1 : 0);
        field.setSelectionRange(end, end);
        field.dispatchEvent(new Event('input', {bubbles: true}));
        hide();
    };

    const show = () => {
        const caret = field.selectionStart ?? field.value.length;
        const typed = typing.exec(field.value.slice(0, caret));
        // A formula only suggests once a letter is typed, as it would otherwise suggest after every number
        if (typed === null || (formula && typed[1] === '')) return hide();

        const fragment = typed[1].toUpperCase();
        const names = [
            ...traitVariables
                .filter((variable) => variable.code !== '')
                .map((variable) => ({name: variable.code, description: `${variable.type === 'set' ? 'Set' : 'Prompt'}: ${variable.name}`})),
            ...state.variables.flatMap((variable) => variable.names.map((name) => ({name, description: variable.description}))),
            ...knownDcs(),
        ];
        const found = [
            ...names.filter((entry) => entry.name.startsWith(fragment)),
            ...names.filter((entry) => !entry.name.startsWith(fragment) && entry.name.includes(fragment)),
        ].slice(0, MAX_OPTIONS);
        if (found.length === 0) return hide();

        matches = found.map((entry) => entry.name);
        active = 0;

        const list = getOptionList();
        list.replaceChildren(...found.map((entry, index) => {
            const item = create('li', index === active ? 'active' : '');
            const name = document.createElement('strong');
            name.textContent = entry.name;
            const description = document.createElement('span');
            description.textContent = entry.description;
            item.append(name, description);
            // Chosen on mousedown, before the field loses focus and hides the list
            item.addEventListener('mousedown', (event) => {
                event.preventDefault();
                accept(entry.name);
            });
            return item;
        }));

        const box = field.getBoundingClientRect();
        list.style.left = `${box.left}px`;
        list.style.top = `${box.bottom + 2}px`;
        list.style.minWidth = `${Math.min(box.width, 360)}px`;
        list.classList.remove('hidden');
    };

    const highlight = () => {
        Array.from(getOptionList().children).forEach((item, index) => item.classList.toggle('active', index === active));
    };

    field.addEventListener('input', show);
    field.addEventListener('click', show);
    field.addEventListener('blur', hide);
    field.addEventListener('keydown', (event: Event) => {
        const key = (event as KeyboardEvent).key;
        if (matches.length === 0) return;

        if (key === 'ArrowDown' || key === 'ArrowUp') {
            event.preventDefault();
            active = (active + (key === 'ArrowDown' ? 1 : matches.length - 1)) % matches.length;
            highlight();
        } else if (key === 'Enter' || key === 'Tab') {
            event.preventDefault();
            accept(matches[active]);
        } else if (key === 'Escape') {
            event.stopPropagation();
            hide();
        }
    });
}
