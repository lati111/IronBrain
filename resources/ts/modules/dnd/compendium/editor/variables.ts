import {Creature, state} from "./state";

/**
 * Variables in the formulas and descriptions of traits, written between angle brackets such as <CON+PROF>. They take
 * the value of the creature that has the trait, and the variables that exist are listed by the server
 */

const ABILITY_BASE = 10;

function findVariable(name: string) {
    const code = name.toUpperCase();
    return state.variables.find((variable) => variable.names.includes(code)) ?? null;
}

function getModifier(score: number): number {
    return Math.floor((score - ABILITY_BASE) / 2);
}

/** Gets the value of a variable for a creature, or null when no variable has the name */
function resolve(name: string, creature: Creature): number | null {
    const variable = findVariable(name);
    if (variable === null || variable.kind === 'text') return null;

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

/** Fills in the variables of a description, so "<CON+PROF> charges" becomes "4 (CON+PROF) charges" */
export function fillDescription(text: string, creature: Creature | null): string {
    if (creature === null) return text;

    return text.replace(/<([^<>]+)>/g, (token, expression: string) => {
        const named = findVariable(expression.trim());
        if (named?.kind === 'text') return String(creature[named.field as keyof Creature] ?? '');

        const value = evaluate(expression, creature);
        if (value === null) return token;

        const plain = /^\s*\d+(\.\d+)?\s*$/.test(expression);
        return plain ? format(value) : `${format(value)} (${expression.trim()})`;
    });
}

/** Describes a formula with what it comes to, so "<CON>+<PROF>" becomes "4 (CON+PROF)" */
export function describeFormula(formula: string, creature: Creature | null): string {
    const written = formula.replace(/[<>]/g, '').trim();
    if (creature === null) return formula;

    const value = evaluate(formula, creature);
    if (value === null || /^[-+]?\s*\d+(\.\d+)?$/.test(written)) return written;

    // A formula that starts with a plus adds something, which the sign shows
    const sign = written.startsWith('+') && value >= 0 ? '+' : '';
    return `${sign}${format(value)} (${written})`;
}

//| Autofill

/** What is being typed as a variable ahead of the caret: the fragment of the name, and where it starts */
const TYPING = /<[^<>]*?([A-Za-z_]*)$/;
const MAX_OPTIONS = 8;

let options: HTMLUListElement | null = null;

function getOptions(): HTMLUListElement {
    if (options === null) {
        options = document.createElement('ul');
        options.className = 'variable-options hidden';
        document.body.appendChild(options);
    }
    return options;
}

/** Suggests variables while one is being typed after a "<" in the field, completed with Enter or Tab */
export function attachAutofill(field: HTMLInputElement | HTMLTextAreaElement): void {
    let matches: string[] = [];
    let active = 0;

    const hide = () => {
        getOptions().classList.add('hidden');
        matches = [];
    };

    const accept = (name: string) => {
        const caret = field.selectionStart ?? field.value.length;
        const before = field.value.slice(0, caret);
        const fragment = TYPING.exec(before)?.[1] ?? '';
        const start = caret - fragment.length;

        // The bracket is closed unless it already is, and the caret goes after it
        const after = field.value.slice(caret);
        const closed = after.startsWith('>') ? 1 : 0;
        const insert = closed === 1 ? name : `${name}>`;
        field.value = field.value.slice(0, start) + insert + after;
        const end = start + name.length + 1;
        field.setSelectionRange(end, end);
        field.dispatchEvent(new Event('input', {bubbles: true}));
        hide();
    };

    const show = () => {
        const caret = field.selectionStart ?? field.value.length;
        const typing = TYPING.exec(field.value.slice(0, caret));
        if (typing === null) return hide();

        const fragment = typing[1].toUpperCase();
        const names = state.variables.flatMap((variable) => variable.names.map((name) => ({name, description: variable.description})));
        const found = [
            ...names.filter((entry) => entry.name.startsWith(fragment)),
            ...names.filter((entry) => !entry.name.startsWith(fragment) && entry.name.includes(fragment)),
        ].slice(0, MAX_OPTIONS);
        if (found.length === 0) return hide();

        matches = found.map((entry) => entry.name);
        active = 0;

        const list = getOptions();
        list.replaceChildren(...found.map((entry, index) => {
            const item = document.createElement('li');
            item.className = index === active ? 'active' : '';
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
        Array.from(getOptions().children).forEach((item, index) => item.classList.toggle('active', index === active));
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
