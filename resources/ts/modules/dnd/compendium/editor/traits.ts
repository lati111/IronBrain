import {openModal} from "../../../../components/modal";
import {Action, getTrait, postCompendium, Resistance, state, Trait} from "./state";
import {getDraft, getOpenTraits, toggleTrait} from "./sheet";
import {openCheatsheet} from "./cheatsheet";
import {attachAutofill, describeFormula, fillDescription} from "./variables";
import {describeEffect, buildResistanceRow} from "./templates";
import {create} from "./dom";

/**
 * The trait modal: a searchable list of traits with a preview of what the selected one grants, which can also be
 * edited in place, or swapped for a new trait
 */

const MODAL_ID = 'trait-modal';

const ACTION_TYPES: [number, string][] = [
    [1, 'Action'],
    [2, 'Bonus action'],
    [3, 'Reaction'],
    [4, 'Legendary action'],
    [0, 'Free action'],
];

const RECHARGE_INTERVALS: [number, string][] = [
    [0, 'Does not recharge'],
    [1, 'Short rest'],
    [2, 'Long rest'],
    [3, 'Dawn'],
];

/** Skills and abilities that can be given proficiency in, offered as suggestions as any code is allowed */
const SKILLS = [
    'ACROBATICS', 'ANIMAL_HANDLING', 'ARCANA', 'ATHLETICS', 'DECEPTION', 'HISTORY', 'INSIGHT', 'INTIMIDATION',
    'INVESTIGATION', 'MEDICINE', 'NATURE', 'PERCEPTION', 'PERFORMANCE', 'PERSUASION', 'RELIGION', 'SLEIGHT_OF_HAND',
    'STEALTH', 'SURVIVAL',
];

const PROFICIENCY_LEVELS: [number, string][] = [
    [0.5, 'Half proficient'],
    [1, 'Proficient'],
    [2, 'Expertise'],
];

/** An action of a trait being edited, which has no uuid until it is saved */
interface ActionDraft {
    uuid: string | null,
    name: string,
    type: number,
    description: string,
}

/** A trait being edited, or made when it has no uuid yet */
interface TraitDraft {
    uuid: string | null,
    name: string,
    description: string,
    stats: {stat: string, formula: string}[],
    rolls: {roll_type: string, formula: string}[],
    proficiencies: {skill: string, level: number}[],
    resources: {name: string, cap_formula: string, recharge_interval: number}[],
    actions: ActionDraft[],
    resistances: Resistance[],
}

/** A category of what a trait grants, in the editor */
interface FormSection {
    title: string,
    element: HTMLElement,
    /** Adds an empty entry and focuses it */
    add: () => void,
    isEmpty: () => boolean,
}

/** The uuid of the trait that is previewed */
let selected: string | null = null;
let editing: TraitDraft | null = null;

function isOpen(): boolean {
    return !document.getElementById(MODAL_ID)!.classList.contains('hidden');
}

function getSearch(): HTMLInputElement {
    return document.getElementById('trait-search') as HTMLInputElement;
}

/** Formats a code such as "SLEIGHT_OF_HAND" for display, as "Sleight of hand" */
function formatCode(code: string): string {
    const words = code.replace(/_/g, ' ').toLowerCase();
    return words.charAt(0).toUpperCase() + words.slice(1);
}

function label(options: [number, string][], value: number): string {
    return options.find(([key]) => key === value)?.[1] ?? String(value);
}

/** Opens the modal, previewing the given trait if there is one */
export function openTraitModal(uuid: string | null = null): void {
    selected = uuid;
    editing = null;
    getSearch().value = '';
    // Opened first, as rendering is skipped while the modal is closed
    openModal(MODAL_ID);
    renderTraitModal();
    getSearch().focus();
}

/** Shows the traits and the selected one. A trait being edited is left alone, so updates arriving don't undo typing */
export function renderTraitModal(): void {
    if (!isOpen()) return;

    renderTraitList();
    if (editing === null) renderDetail();
}

//| List

export function renderTraitList(): void {
    const search = getSearch().value.trim().toLowerCase();
    const open = getOpenTraits();
    const matches = state.compendium.traits
        .filter((trait) => trait.name.toLowerCase().includes(search))
        .sort((a, b) => Number(open?.includes(b.uuid) ?? false) - Number(open?.includes(a.uuid) ?? false) || a.name.localeCompare(b.name));
    const list = document.getElementById('trait-list')!;

    list.replaceChildren(...matches.map((trait) => {
        const row = create('li', 'template-row');
        row.dataset.uuid = trait.uuid;
        row.classList.toggle('active', trait.uuid === selected);
        row.tabIndex = 0;

        if (open !== null) {
            const checkbox = create('input', 'template-assign');
            checkbox.type = 'checkbox';
            checkbox.checked = open.includes(trait.uuid);
            checkbox.title = checkbox.checked ? 'Remove from this creature' : 'Add to this creature';
            checkbox.addEventListener('click', (event) => event.stopPropagation());
            checkbox.addEventListener('change', () => {
                toggleTrait(trait.uuid);
                renderTraitModal();
            });
            row.appendChild(checkbox);
        }

        row.appendChild(create('span', 'truncate flex-1', trait.name));
        row.addEventListener('click', () => select(trait.uuid));
        row.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' && event.target === row) select(trait.uuid);
        });
        return row;
    }));

    if (matches.length === 0) {
        list.appendChild(create('li', 'template-none', state.compendium.traits.length === 0 ? 'No traits yet' : 'No traits match'));
    }
}

/** Asks before leaving a trait that is being edited */
function leaveEdit(): boolean {
    return editing === null || window.confirm('Discard your changes to this trait?');
}

function select(uuid: string): void {
    if (uuid === selected && editing === null) return;
    if (!leaveEdit()) return;

    selected = uuid;
    editing = null;
    renderTraitList();
    renderDetail();
}

export function setupTraitModal(): void {
    getSearch().addEventListener('keydown', (event) => {
        if (event.key !== 'Enter') return;

        event.preventDefault();
        const first = document.querySelector<HTMLElement>('#trait-list .template-row');
        if (first !== null) select(first.dataset.uuid!);
    });
}

//| Detail

function renderDetail(): void {
    const detail = document.getElementById('trait-detail')!;
    const trait = selected === null ? null : getTrait(selected);

    if (editing !== null) {
        detail.replaceChildren(buildEditor(editing));
        return;
    }

    if (trait === null) {
        selected = null;
        detail.replaceChildren(create('p', 'template-none', 'Pick a trait to see what it does, or make a new one.'));
        return;
    }

    const edit = create('button', 'interactive px-4 py-1 ml-auto', 'Edit');
    edit.type = 'button';
    edit.addEventListener('click', () => startEdit(toDraft(trait)));
    const header = create('div', 'flex items-center gap-2');
    header.append(create('h3', 'text-xl font-semibold truncate', trait.name), edit);

    const users = state.compendium.creatures.filter((other) => other.traits.includes(trait.uuid)).length;
    const children: HTMLElement[] = [
        header,
        create('p', 'text-sm text-gray-500', `Used by ${users} ${users === 1 ? 'creature' : 'creatures'}`),
    ];
    // With a creature open, variables show the values they have for it. Otherwise they are shown as written
    const creature = getDraft(state.selected);
    if (creature !== null) {
        children.push(create('p', 'text-sm text-gray-500', `Values are those of ${creature.name}`));
    }
    if (trait.description) children.push(create('p', 'whitespace-pre-line mt-2', fillDescription(trait.description, creature)));

    const sections: [string, string[]][] = [
        ['Resistances', trait.resistances.map(describeEffect)],
        ['Proficiencies', trait.proficiencies.map((proficiency) => `${formatCode(proficiency.skill)} (${label(PROFICIENCY_LEVELS, proficiency.level).toLowerCase()})`)],
        ['Modifiers', [
            ...trait.stats.map((stat) => `${formatCode(stat.stat)} ${describeFormula(stat.formula, creature)}`),
            ...trait.rolls.map((roll) => `${formatCode(roll.roll_type)} rolls ${describeFormula(roll.formula, creature)}`),
        ]],
        ['Resources', trait.resources.map((resource) => `${resource.name} (${describeFormula(resource.cap_formula, creature)}, ${label(RECHARGE_INTERVALS, resource.recharge_interval).toLowerCase()})`)],
    ];
    for (const [heading, lines] of sections) {
        if (lines.length === 0) continue;

        children.push(create('h4', 'template-heading', heading));
        const list = create('ul', 'template-effects');
        lines.forEach((line) => list.appendChild(create('li', '', line)));
        children.push(list);
    }

    if (trait.actions.length > 0) {
        children.push(create('h4', 'template-heading', 'Actions'));
        for (const action of trait.actions) {
            const entry = create('p', 'mt-1');
            entry.append(create('strong', '', `${action.name} `), create('span', 'text-gray-500', `(${label(ACTION_TYPES, action.type).toLowerCase()}) `), fillDescription(action.description, creature));
            children.push(entry);
        }
    }

    if (children.length === (creature === null ? 2 : 3) && !trait.description) {
        children.push(create('p', 'text-gray-400 mt-2', 'This trait does not grant anything yet.'));
    }

    detail.replaceChildren(...children);
}

function toDraft(trait: Trait): TraitDraft {
    return {
        uuid: trait.uuid,
        name: trait.name,
        description: trait.description ?? '',
        stats: trait.stats.map((stat) => ({...stat})),
        rolls: trait.rolls.map((roll) => ({...roll})),
        proficiencies: trait.proficiencies.map((proficiency) => ({...proficiency})),
        resources: trait.resources.map((resource) => ({...resource})),
        actions: trait.actions.map((action: Action) => ({uuid: action.uuid, name: action.name, type: action.type, description: action.description})),
        resistances: trait.resistances.map((resistance) => ({...resistance})),
    };
}

//| Editing

export function startNewTrait(): void {
    if (!leaveEdit()) return;
    selected = null;
    startEdit({uuid: null, name: '', description: '', stats: [], rolls: [], proficiencies: [], resources: [], actions: [], resistances: []});
    renderTraitList();
    document.querySelector<HTMLInputElement>('#trait-detail input[name="name"]')?.focus();
}

function startEdit(draft: TraitDraft): void {
    editing = draft;
    renderDetail();
}

function buildEditor(draft: TraitDraft): HTMLElement {
    const form = create('form', 'flex flex-col gap-3 flex-1');
    form.autocomplete = 'off';
    form.addEventListener('submit', (event) => {
        event.preventDefault();
        void saveTrait();
    });

    const heading = create('div', 'flex items-center gap-2');
    const cheatsheet = create('button', 'interactive ml-auto text-sm', 'Variable cheatsheet');
    cheatsheet.type = 'button';
    cheatsheet.addEventListener('click', openCheatsheet);
    cheatsheet.title = 'Variables such as <CON+PROF> can be used in formulas and descriptions';
    heading.append(create('h3', 'text-xl font-semibold', draft.uuid === null ? 'New trait' : 'Edit trait'), cheatsheet);
    form.appendChild(heading);

    const name = create('input', 'underlined');
    name.type = 'text';
    name.name = 'name';
    name.maxLength = 64;
    name.required = true;
    name.placeholder = 'Trait name';
    name.value = draft.name;
    name.addEventListener('input', () => draft.name = name.value);
    form.appendChild(name);

    const description = create('textarea', 'trait-description');
    description.rows = 3;
    description.maxLength = 5000;
    description.placeholder = 'Description';
    description.value = draft.description;
    attachAutofill(description);
    description.addEventListener('input', () => draft.description = description.value);
    form.appendChild(description);

    const sections = [
        buildSection('Resistances', draft.resistances, '+ Resistance',
            () => ({element: state.elements[0], stage: 0, is_base: false}),
            (resistance, remove) => buildResistanceRow(resistance, remove)),
        buildSection('Proficiencies', draft.proficiencies, '+ Proficiency',
            () => ({skill: '', level: 1}),
            (proficiency, remove) => buildProficiencyRow(proficiency, remove)),
        buildSection('Stat modifiers', draft.stats, '+ Stat',
            () => ({stat: '', formula: ''}),
            (stat, remove) => buildPairRow(stat, 'stat', 'Stat', remove)),
        buildSection('Roll modifiers', draft.rolls, '+ Roll',
            () => ({roll_type: '', formula: ''}),
            (roll, remove) => buildPairRow(roll, 'roll_type', 'Roll type', remove)),
        buildSection('Resources', draft.resources, '+ Resource',
            () => ({name: '', cap_formula: '', recharge_interval: 2}),
            (resource, remove) => buildResourceRow(resource, remove)),
        buildSection('Actions', draft.actions, '+ Action',
            () => ({uuid: null, name: '', type: 1, description: ''}),
            (action, remove) => buildActionRow(action, remove)),
    ];

    // Categories without anything in them are hidden, and are added through the selector, which starts them off with an empty entry
    const picker = create('select', 'trait-category-picker');
    const refreshPicker = () => {
        const empty = sections.filter((section) => section.isEmpty());
        picker.replaceChildren(create('option', '', '+ Add a type of change...'), ...empty.map((section) => {
            const option = create('option', '', section.title);
            option.value = section.title;
            return option;
        }));
        picker.value = '';
        picker.style.display = empty.length === 0 ? 'none' : '';
    };
    picker.addEventListener('change', () => {
        sections.find((section) => section.title === picker.value)?.add();
    });
    form.addEventListener('sectionchange', refreshPicker);
    refreshPicker();

    form.append(picker, ...sections.map((section) => section.element));

    const buttons = create('div', 'flex gap-2 mt-auto pt-4');
    const cancel = create('button', 'cancel_interactive px-4 py-2', 'Cancel');
    cancel.type = 'button';
    cancel.addEventListener('click', () => {
        if (!leaveEdit()) return;
        editing = null;
        renderTraitModal();
    });
    const save = create('button', 'interactive px-4 py-2', 'Save');
    save.type = 'submit';
    save.dataset.dusk = 'trait-save';
    buttons.append(save, cancel);
    form.appendChild(buttons);

    return form;
}

/**
 * Builds a heading, the rows of a list and a button to add a row. Rows are added and removed without redrawing the form.
 * The section is hidden while it has no rows, and tells the form when that changes
 */
function buildSection<T>(title: string, items: T[], addLabel: string, makeItem: () => T,
                         buildRow: (item: T, remove: () => void) => HTMLElement): FormSection {
    const element = create('div', 'flex flex-col gap-2');
    element.appendChild(create('h4', 'template-heading', title));

    const refresh = () => {
        element.style.display = items.length === 0 ? 'none' : '';
        element.dispatchEvent(new CustomEvent('sectionchange', {bubbles: true}));
    };

    const rows = create('div', 'flex flex-col gap-2');
    const addRow = (item: T) => {
        const row = buildRow(item, () => {
            items.splice(items.indexOf(item), 1);
            row.remove();
            refresh();
        });
        rows.appendChild(row);
        return row;
    };
    items.forEach(addRow);
    element.appendChild(rows);

    const add = () => {
        const item = makeItem();
        items.push(item);
        const row = addRow(item);
        refresh();
        row.querySelector<HTMLElement>('input, select, textarea')?.focus();
    };

    const button = create('button', 'interactive px-3 py-1 self-start', addLabel);
    button.type = 'button';
    button.addEventListener('click', add);
    element.appendChild(button);

    element.style.display = items.length === 0 ? 'none' : '';
    return {title, element, add, isEmpty: () => items.length === 0};
}

function textInput(value: string, placeholder: string, onInput: (value: string) => void, maxLength = 255): HTMLInputElement {
    const input = create('input', 'underlined');
    input.type = 'text';
    input.maxLength = maxLength;
    input.required = true;
    input.placeholder = placeholder;
    input.value = value;
    input.addEventListener('input', () => onInput(input.value));
    return input;
}

function selectInput(options: [number, string][], value: number, onChange: (value: number) => void): HTMLSelectElement {
    const select = create('select');
    for (const [key, text] of options) {
        const option = create('option', '', text);
        option.value = String(key);
        select.appendChild(option);
    }
    select.value = String(value);
    select.addEventListener('change', () => onChange(Number(select.value)));
    return select;
}

function removeButton(remove: () => void): HTMLButtonElement {
    const button = create('button', 'template-remove', '×');
    button.type = 'button';
    button.title = 'Remove';
    button.addEventListener('click', remove);
    return button;
}

/** A row of a code, such as a stat or a type of roll, and a formula */
function buildPairRow<T extends {formula: string}>(item: T, field: keyof T & string, codeLabel: string, remove: () => void): HTMLElement {
    const row = create('div', 'template-resistance');
    const code = textInput(String(item[field]), codeLabel, (value) => (item as any)[field] = value, 64);
    const formula = textInput(item.formula, 'Formula', (value) => item.formula = value);
    attachAutofill(formula);
    row.append(code, formula, removeButton(remove));
    return row;
}

function buildProficiencyRow(proficiency: {skill: string, level: number}, remove: () => void): HTMLElement {
    const row = create('div', 'template-resistance');
    const skill = textInput(proficiency.skill, 'Skill', (value) => proficiency.skill = value, 64);
    skill.setAttribute('list', 'skill-options');
    if (document.getElementById('skill-options') === null) {
        const list = create('datalist');
        list.id = 'skill-options';
        SKILLS.forEach((code) => list.appendChild(create('option', '', code)));
        document.body.appendChild(list);
    }

    row.append(skill, selectInput(PROFICIENCY_LEVELS, proficiency.level, (value) => proficiency.level = value), removeButton(remove));
    return row;
}

function buildResourceRow(resource: {name: string, cap_formula: string, recharge_interval: number}, remove: () => void): HTMLElement {
    const row = create('div', 'template-resistance');
    const cap = textInput(resource.cap_formula, 'Resource cap', (value) => resource.cap_formula = value);
    attachAutofill(cap);
    row.append(
        textInput(resource.name, 'Name', (value) => resource.name = value, 64),
        cap,
        selectInput(RECHARGE_INTERVALS, resource.recharge_interval, (value) => resource.recharge_interval = value),
        removeButton(remove),
    );
    return row;
}

function buildActionRow(action: ActionDraft, remove: () => void): HTMLElement {
    const row = create('div', 'trait-action');

    const top = create('div', 'template-resistance');
    top.append(
        textInput(action.name, 'Action name', (value) => action.name = value, 64),
        selectInput(ACTION_TYPES, action.type, (value) => action.type = value),
        removeButton(remove),
    );

    const description = create('textarea', 'trait-description');
    description.rows = 2;
    description.maxLength = 5000;
    description.placeholder = 'Description';
    description.value = action.description;
    attachAutofill(description);
    description.addEventListener('input', () => action.description = description.value);

    row.append(top, description);
    return row;
}

async function saveTrait(): Promise<void> {
    if (editing === null) return;

    const draft = editing;
    const name = draft.name.trim();
    if (name === '') return;

    const url = draft.uuid === null ? `${state.apiUrl}/trait/create` : `${state.apiUrl}/trait/${draft.uuid}/edit`;
    const data = await postCompendium(url, JSON.stringify({
        name,
        description: draft.description,
        stats: draft.stats,
        rolls: draft.rolls,
        proficiencies: draft.proficiencies,
        resources: draft.resources,
        actions: draft.actions,
        resistances: draft.resistances,
    }));
    if (data === null) return;

    editing = null;
    selected = data.uuid;
    renderTraitModal();
}
