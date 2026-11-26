import {openModal} from "../../../../components/modal";
import {toast} from "../../../../main";
import {Action, Cost, Creature, EffectNode, getCreature, getTrait, isListed, newResistance, postCompendium, ReactionTrigger, Resistance, state, Trait, TraitResource, TraitVariable, TraitVariableType} from "./state";
import {getDraft, getOpenTraits, setTraitValue, toggleTrait} from "./sheet";
import {openCheatsheet} from "./cheatsheet";
import {codeFromName} from "./dcs";
import {attachAutofill, describeFormula, fillDescription, inTrait, missingValues, richText, suggestTraitVariables} from "./variables";
import {describeEffect, buildResistanceRow} from "./templates";
import {create, createNumberInput, createRemoveButton, createSelect, createTextInput, formatCode, SelectOption} from "./dom";
import {buildEffectsEditor, copyEffects, countEffects, describeEffects} from "./effects";
import {codeOfResource, describeCosts, knownResources} from "./resources";
import {buildTriggerEditor, describeTrigger, newTrigger} from "./triggers";
import {buildUsageEditor, copyUsage, describeLegendaryCost, describeUsage, LEGENDARY, Usage} from "./usage";

/**
 * The trait modal: a searchable list of traits with a preview of what the selected one grants, which can be edited in
 * place, or a new trait made
 */

const MODAL_ID = 'trait-modal';

/** The type of action that is a reaction, the only kind with a trigger */
const REACTION = 3;

const ACTION_TYPES: SelectOption[] = [
    [1, 'Action'],
    [2, 'Bonus action'],
    [REACTION, 'Reaction'],
    [LEGENDARY, 'Legendary action'],
    [0, 'Free action'],
];

const RECHARGE_INTERVALS: SelectOption[] = [
    [0, 'Does not recharge'],
    [1, 'Short rest'],
    [2, 'Long rest'],
    [3, 'Dawn'],
];

/** Whether a resource row gives a resource of its own or increases one another trait gives */
const RESOURCE_MODES: SelectOption[] = [
    [0, 'Gives'],
    [1, 'Increases'],
];

/** Skills that can be given proficiency in, offered as suggestions as any code is allowed */
const SKILLS = [
    'ACROBATICS', 'ANIMAL_HANDLING', 'ARCANA', 'ATHLETICS', 'DECEPTION', 'HISTORY', 'INSIGHT', 'INTIMIDATION',
    'INVESTIGATION', 'MEDICINE', 'NATURE', 'PERCEPTION', 'PERFORMANCE', 'PERSUASION', 'RELIGION', 'SLEIGHT_OF_HAND',
    'STEALTH', 'SURVIVAL',
];

const PROFICIENCY_LEVELS: SelectOption[] = [
    [0.5, 'Half proficient'],
    [1, 'Proficient'],
    [2, 'Expertise'],
];

/** Whether a variable gets its value from each creature the trait is added to, or when the trait is used */
const VARIABLE_TYPES: SelectOption[] = [
    ['set', 'Set per creature'],
    ['prompt', 'Asked when used'],
];

/** The pattern codes of variables follow, kept in line with the server */
const CODE_PATTERN = /^[A-Z][A-Z0-9_]*$/;
const CODE_LENGTH = 32;

/** A variable of a trait being edited, which remembers whether its code was typed or is still made from its name */
interface VariableDraft extends TraitVariable {
    typedCode: boolean,
}

/** An action of a trait being edited, which has no uuid until it is saved */
interface ActionDraft extends Usage {
    /** What effects refer to the action by: its uuid, or a made up key until it has one */
    key: string,
    uuid: string | null,
    name: string,
    type: number,
    description: string,
    effects: EffectNode[],
    costs: Cost[],
    /** Kept while the action isn't a reaction, but only saved for reactions */
    trigger: ReactionTrigger | null,
    /** Kept while the action isn't a legendary action, but only used for those */
    legendary_cost: number,
}

/** A trait being edited, which has no uuid until it is saved */
interface TraitDraft {
    uuid: string | null,
    name: string,
    description: string,
    /** Whether a new trait is made unique to the open creature, which can't be changed once it is saved */
    unique: boolean,
    variables: VariableDraft[],
    stats: {stat: string, formula: string}[],
    rolls: {roll_type: string, formula: string}[],
    proficiencies: {skill: string, level: number}[],
    resources: TraitResource[],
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

/** Counts the actions made while editing, to give each a key */
let newActions = 0;

function isOpen(): boolean {
    return !document.getElementById(MODAL_ID)!.classList.contains('hidden');
}

function getSearch(): HTMLInputElement {
    return document.getElementById('trait-search') as HTMLInputElement;
}

function optionLabel(options: SelectOption[], value: number): string {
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

export function setupTraitModal(): void {
    getSearch().addEventListener('keydown', (event) => {
        if (event.key !== 'Enter') return;

        event.preventDefault();
        const first = document.querySelector<HTMLElement>('#trait-list .template-row');
        if (first !== null) select(first.dataset.uuid!);
    });
}

//| List

/** Lists the traits matching the search, those of the open creature first */
export function renderTraitList(): void {
    const search = getSearch().value.trim().toLowerCase();
    const open = getOpenTraits();
    const isAssigned = (uuid: string) => open?.includes(uuid) ?? false;
    const listed = state.compendium.traits.filter(isListed);
    const matches = listed
        .filter((trait) => trait.name.toLowerCase().includes(search))
        .sort((a, b) => Number(isAssigned(b.uuid)) - Number(isAssigned(a.uuid)) || a.name.localeCompare(b.name));
    const list = document.getElementById('trait-list')!;

    list.replaceChildren(...matches.map((trait) => {
        const row = create('li', 'template-row');
        row.dataset.uuid = trait.uuid;
        row.classList.toggle('active', trait.uuid === selected);
        row.tabIndex = 0;

        if (open !== null) row.appendChild(buildAssignCheckbox(trait, open.includes(trait.uuid)));

        row.appendChild(create('span', 'truncate flex-1', trait.name));
        row.addEventListener('click', () => select(trait.uuid));
        row.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' && event.target === row) select(trait.uuid);
        });
        return row;
    }));

    if (matches.length === 0) {
        const text = listed.length === 0 ? 'No traits yet' : 'No traits match';
        list.appendChild(create('li', 'template-none', text));
    }
}

/** The checkbox that adds a trait to the open creature, or takes it away */
function buildAssignCheckbox(trait: Trait, assigned: boolean): HTMLInputElement {
    const checkbox = create('input', 'template-assign');
    checkbox.type = 'checkbox';
    checkbox.checked = assigned;
    checkbox.title = assigned ? 'Remove from this creature' : 'Add to this creature';
    checkbox.addEventListener('click', (event) => event.stopPropagation());
    checkbox.addEventListener('change', () => {
        toggleTrait(trait.uuid);

        // A trait with set variables needs values for the creature, which are filled in on its preview
        const creature = getDraft(state.selected);
        const needsValues = creature !== null && checkbox.checked && missingValues(trait, creature).length > 0;
        if (needsValues && editing === null) selected = trait.uuid;
        renderTraitModal();
        if (needsValues) document.querySelector<HTMLInputElement>('#trait-detail .trait-value')?.focus();
    });
    return checkbox;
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

//| Detail

function renderDetail(): void {
    const detail = document.getElementById('trait-detail')!;

    if (editing !== null) {
        detail.replaceChildren(buildEditor(editing));
        return;
    }
    suggestTraitVariables([]);

    const trait = selected === null ? null : getTrait(selected);
    if (trait === null) {
        selected = null;
        detail.replaceChildren(create('p', 'template-none', 'Pick a trait to see what it does, or make a new one.'));
        return;
    }

    // The creature saves while its values are typed, and the update that follows would otherwise take the focus away
    const active = document.activeElement;
    const typing = active instanceof HTMLInputElement && active.classList.contains('trait-value') ? active : null;
    detail.replaceChildren(...buildPreview(trait));
    if (typing === null) return;

    const field = detail.querySelector<HTMLInputElement>(`.trait-value[data-code="${typing.dataset.code}"]`);
    field?.focus();
    field?.setSelectionRange(typing.selectionStart, typing.selectionEnd);
}

/** What a trait grants. With a creature open, variables show the values they have for it, otherwise they're as written */
function buildPreview(trait: Trait): HTMLElement[] {
    const edit = create('button', 'interactive px-4 py-1 ml-auto', 'Edit');
    edit.type = 'button';
    edit.addEventListener('click', () => startEdit(toDraft(trait)));
    const header = create('div', 'flex items-center gap-2');
    header.append(create('h3', 'text-xl font-semibold truncate', trait.name), edit);

    const users = state.compendium.creatures.filter((creature) => creature.traits.includes(trait.uuid)).length;
    const owner = trait.statblock_uuid === null ? null : getCreature(trait.statblock_uuid);
    const usage = owner !== null ? `Unique to ${owner.name}` : `Used by ${users} ${users === 1 ? 'creature' : 'creatures'}`;
    const children: HTMLElement[] = [header, create('p', 'text-sm text-gray-500', usage)];

    const creature = getDraft(state.selected);
    if (creature !== null) {
        children.push(create('p', 'text-sm text-gray-500', `Values are those of ${creature.name}`));
    }

    // What the trait grants is read out again as values are typed, while the fields they are typed in stay
    const grants = create('div');
    const renderGrants = () => grants.replaceChildren(...buildGrantsPreview(trait, inTrait(getDraft(state.selected), trait.uuid)));
    if (trait.variables.length > 0) {
        children.push(create('h4', 'template-heading', 'Variables'));
        children.push(...trait.variables.map((variable) => buildVariablePreview(trait, variable, creature, renderGrants)));
    }
    renderGrants();
    children.push(grants);

    if (!trait.description && trait.variables.length === 0 && grants.childElementCount === 0) {
        children.push(create('p', 'text-gray-400 mt-2', 'This trait does not grant anything yet.'));
    }
    return children;
}

/**
 * A variable of a trait. With a creature open that has the trait, a set variable can be given its value for the
 * creature
 */
function buildVariablePreview(trait: Trait, variable: TraitVariable, creature: Creature | null,
                              onInput: () => void): HTMLElement {
    const row = create('div', 'template-resistance');
    row.append(create('span', '', variable.name), create('code', 'text-sm text-gray-500', variable.code));

    if (variable.type === 'prompt') {
        row.appendChild(create('span', 'text-sm text-gray-500 ml-auto', 'asked for when used'));
        return row;
    }
    if (creature === null || !creature.traits.includes(trait.uuid)) {
        row.appendChild(create('span', 'text-sm text-gray-500 ml-auto', 'set per creature'));
        return row;
    }

    const value = createTextInput(creature.trait_values[trait.uuid]?.[variable.code] ?? '', '1d8', (text) => {
        setTraitValue(trait.uuid, variable.code, text);
        onInput();
    });
    value.classList.add('trait-value', 'ml-auto');
    value.title = `What ${variable.code} stands for on ${creature.name}`;
    value.dataset.dusk = 'trait-value';
    value.dataset.code = variable.code;
    attachAutofill(value, true);
    row.appendChild(value);
    return row;
}

/** The description of a trait, what it grants and its actions, with the values a creature gives them */
function buildGrantsPreview(trait: Trait, creature: Creature | null): HTMLElement[] {
    const children: HTMLElement[] = [];
    if (trait.description) {
        const description = create('p', 'whitespace-pre-line mt-2');
        description.append(...richText(fillDescription(trait.description, creature)));
        children.push(description);
    }

    const grants = describeGrants(trait, creature).filter(([, lines]) => lines.length > 0);
    for (const [heading, lines] of grants) {
        const list = create('ul', 'template-effects');
        for (const line of lines) {
            const item = create('li');
            item.append(...richText(line));
            list.appendChild(item);
        }
        children.push(create('h4', 'template-heading', heading), list);
    }

    if (trait.actions.length > 0) {
        children.push(create('h4', 'template-heading', 'Actions'));
        children.push(...trait.actions.map((action) => buildActionPreview(action, creature)));
    }
    return children;
}

/** Lines describing what a trait grants besides its actions, under their heading */
function describeGrants(trait: Trait, creature: Creature | null): [string, string[]][] {
    const describeProficiency = (proficiency: {skill: string, level: number}) =>
        `${formatCode(proficiency.skill)} (${optionLabel(PROFICIENCY_LEVELS, proficiency.level).toLowerCase()})`;
    const describeResource = (resource: TraitResource) => {
        const cap = describeFormula(resource.cap_formula, creature);
        return resource.increase
            ? `${resource.name} increased by ${cap}`
            : `${resource.name} (${cap}, ${optionLabel(RECHARGE_INTERVALS, resource.recharge_interval).toLowerCase()})`;
    };

    return [
        ['Resistances', trait.resistances.map(describeEffect)],
        ['Proficiencies', trait.proficiencies.map(describeProficiency)],
        ['Modifiers', [
            ...trait.stats.map((stat) => `${formatCode(stat.stat)} ${describeFormula(stat.formula, creature)}`),
            ...trait.rolls.map((roll) => `${formatCode(roll.roll_type)} rolls ${describeFormula(roll.formula, creature)}`),
        ]],
        ['Resources', trait.resources.map(describeResource)],
    ];
}

/** An action as a statblock writes it: its name, what kind of action it is, how often it can be used and its costs */
function buildActionPreview(action: Action, creature: Creature | null): HTMLElement {
    const costs = describeCosts(action, creature);
    const notes = [
        optionLabel(ACTION_TYPES, action.type).toLowerCase(),
        describeLegendaryCost(action).toLowerCase(),
        describeUsage(action, creature),
        costs === '' ? '' : `costs ${costs}`,
    ].filter((note) => note !== '');
    const about = create('span', 'text-gray-500');
    about.append(...richText(`(${notes.join(', ')}) `));

    const entry = create('p', 'mt-1');
    entry.append(create('strong', '', `${action.name} `), about, ...richText(fillDescription(action.description, creature)));

    // A written description says it all, so the trigger and effects are only read out without one
    if ((action.description ?? '').trim() !== '') return entry;

    if (action.type === REACTION && action.trigger) {
        entry.append(create('span', 'block text-sm italic', describeTrigger(action.trigger)));
    }
    const effects = describeEffects(action.effects, creature);
    if (effects !== '') {
        const line = create('span', 'block text-sm');
        line.append(...richText(effects));
        entry.append(line);
    }
    return entry;
}

function toDraft(trait: Trait): TraitDraft {
    return {
        uuid: trait.uuid,
        name: trait.name,
        description: trait.description ?? '',
        unique: trait.statblock_uuid !== null,
        variables: trait.variables.map((variable) => ({...variable, typedCode: variable.code !== codeFromName(variable.name)})),
        stats: trait.stats.map((stat) => ({...stat})),
        rolls: trait.rolls.map((roll) => ({...roll})),
        proficiencies: trait.proficiencies.map((proficiency) => ({...proficiency})),
        resources: trait.resources.map((resource) => ({...resource, increase: resource.increase ?? false})),
        actions: trait.actions.map(toActionDraft),
        resistances: trait.resistances.map((resistance) => ({...resistance})),
    };
}

function toActionDraft(action: Action): ActionDraft {
    return {
        key: action.uuid,
        uuid: action.uuid,
        name: action.name,
        type: action.type,
        description: action.description,
        ...copyUsage(action),
        legendary_cost: action.legendary_cost ?? 1,
        effects: copyEffects(action.effects),
        costs: (action.costs ?? []).map((cost) => ({...cost})),
        trigger: action.trigger ? {...action.trigger} : action.type === REACTION ? newTrigger() : null,
    };
}

function newAction(): ActionDraft {
    return {
        key: `new-${++newActions}`,
        uuid: null,
        name: '',
        type: 1,
        description: '',
        ...copyUsage({}),
        legendary_cost: 1,
        effects: [],
        costs: [],
        trigger: null,
    };
}

//| Editing

export function startNewTrait(): void {
    if (!leaveEdit()) return;

    selected = null;
    startEdit({
        uuid: null, name: '', description: '', unique: false, variables: [], stats: [], rolls: [], proficiencies: [],
        resources: [], actions: [], resistances: [],
    });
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

    const name = createTextInput(draft.name, 'Trait name', (value) => draft.name = value, 64);
    name.name = 'name';

    suggestTraitVariables(draft.variables);
    const sections = buildSections(draft);
    const creature = getDraft(state.selected);
    form.append(
        buildEditorHeading(draft),
        name,
        ...(draft.uuid === null && creature !== null ? [buildUniqueCheckbox(draft, creature)] : []),
        buildDescriptionInput(draft.description, 3, (value) => draft.description = value),
        buildSectionPicker(form, sections),
        ...sections.map((section) => section.element),
        buildEditorButtons(),
    );
    return form;
}

function buildEditorHeading(draft: TraitDraft): HTMLElement {
    const cheatsheet = create('button', 'interactive ml-auto text-sm', 'Variable cheatsheet');
    cheatsheet.type = 'button';
    cheatsheet.addEventListener('click', openCheatsheet);
    cheatsheet.title = 'Variables such as <CON+PROF> can be used in formulas and descriptions';

    const heading = create('div', 'flex items-center gap-2');
    heading.append(create('h3', 'text-xl font-semibold', draft.uuid === null ? 'New trait' : 'Edit trait'), cheatsheet);
    return heading;
}

/** The checkbox that makes a new trait unique to the open creature, so it is left out of the lists of every other */
function buildUniqueCheckbox(draft: TraitDraft, creature: Creature): HTMLElement {
    const checkbox = create('input', 'template-assign');
    checkbox.type = 'checkbox';
    checkbox.checked = draft.unique;
    checkbox.dataset.dusk = 'trait-unique';
    checkbox.addEventListener('change', () => draft.unique = checkbox.checked);

    const label = create('label', 'flex items-center gap-2 text-sm');
    label.title = 'Only this creature can have the trait, which can not be changed once it is saved';
    label.append(checkbox, create('span', '', `Unique to ${creature.name}`));
    return label;
}

function buildEditorButtons(): HTMLElement {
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

    const buttons = create('div', 'flex gap-2 mt-auto pt-4');
    buttons.append(save, cancel);
    return buttons;
}

function buildDescriptionInput(value: string, rows: number, onInput: (value: string) => void): HTMLTextAreaElement {
    const description = create('textarea', 'trait-description');
    description.rows = rows;
    description.maxLength = 5000;
    description.placeholder = 'Description';
    description.value = value;
    attachAutofill(description);
    description.addEventListener('input', () => onInput(description.value));
    return description;
}

function buildSections(draft: TraitDraft): FormSection[] {
    return [
        buildSection('Variables', draft.variables, '+ Variable',
            (): VariableDraft => ({type: 'set', name: '', code: '', typedCode: false}),
            buildVariableRow),
        buildSection('Resistances', draft.resistances, '+ Resistance',
            () => newResistance(state.elements[0]),
            buildResistanceRow),
        buildSection('Proficiencies', draft.proficiencies, '+ Proficiency',
            () => ({skill: '', level: 1}),
            buildProficiencyRow),
        buildSection('Stat modifiers', draft.stats, '+ Stat',
            () => ({stat: '', formula: ''}),
            (stat, remove) => buildFormulaRow(stat, 'stat', 'Stat', remove)),
        buildSection('Roll modifiers', draft.rolls, '+ Roll',
            () => ({roll_type: '', formula: ''}),
            (roll, remove) => buildFormulaRow(roll, 'roll_type', 'Roll type', remove)),
        buildSection('Resources', draft.resources, '+ Resource',
            () => ({name: '', cap_formula: '', recharge_interval: 2, increase: false}),
            (resource, remove) => buildResourceRow(resource, draft, remove)),
        buildSection('Actions', draft.actions, '+ Action',
            newAction,
            (action, remove) => buildActionRow(action, draft, remove)),
    ];
}

/**
 * The select that adds a category. Empty categories are hidden, and are added through this select, which starts them
 * off with an empty entry
 */
function buildSectionPicker(form: HTMLElement, sections: FormSection[]): HTMLSelectElement {
    const picker = create('select', 'trait-category-picker');
    const refresh = () => {
        const empty = sections.filter((section) => section.isEmpty());
        // Without an empty value, the placeholder would take its text as value
        const placeholder = create('option', '', '+ Add property');
        placeholder.value = '';
        picker.replaceChildren(placeholder, ...empty.map((section) => {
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
    form.addEventListener('sectionchange', refresh);
    refresh();
    return picker;
}

/**
 * A heading, the rows of a list and a button to add a row. Rows are added and removed without redrawing the form, and
 * the section is hidden while it has no rows, which it tells the form about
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

/** A select of numbered options, which passes the chosen number on */
function createNumberSelect(options: SelectOption[], value: number, onChange: (value: number) => void): HTMLSelectElement {
    const select = createSelect(options, value);
    select.addEventListener('change', () => onChange(Number(select.value)));
    return select;
}

/** A row of a code, such as a stat or a type of roll, and the formula it is modified by */
function buildFormulaRow<T extends {formula: string}>(item: T, field: keyof T & string, codeLabel: string,
                                                      remove: () => void): HTMLElement {
    const code = createTextInput(String(item[field]), codeLabel, (value) => (item as any)[field] = value, 64);
    const formula = createTextInput(item.formula, 'Formula', (value) => item.formula = value);
    attachAutofill(formula, true);

    const row = create('div', 'template-resistance');
    row.append(code, formula, createRemoveButton(remove));
    return row;
}

/**
 * A variable of the trait: whether it is set per creature or asked for when used, what it is for and the code formulas
 * use it by, which follows the name until it is typed itself
 */
function buildVariableRow(variable: VariableDraft, remove: () => void): HTMLElement {
    const type = createSelect(VARIABLE_TYPES, variable.type);
    type.title = 'Set by each creature the trait is added to, or asked for each time the trait is used';
    type.addEventListener('change', () => variable.type = type.value as TraitVariableType);

    const code = createTextInput(variable.code, 'BITE_DAMAGE', () => {
        const caret = code.selectionStart;
        code.value = code.value.toUpperCase().replace(/[^A-Z0-9_]/g, '_');
        code.setSelectionRange(caret, caret);
        variable.code = code.value;
        variable.typedCode = code.value !== '';
    }, CODE_LENGTH);
    code.title = 'The variable formulas use it by';

    const name = createTextInput(variable.name, 'Bite damage', (value) => {
        variable.name = value;
        if (!variable.typedCode) variable.code = code.value = codeFromName(value);
    }, 64);
    name.title = 'What the variable is for';

    const row = create('div', 'template-resistance');
    row.dataset.dusk = 'trait-variable';
    row.append(type, name, code, createRemoveButton(remove));
    return row;
}

function buildProficiencyRow(proficiency: {skill: string, level: number}, remove: () => void): HTMLElement {
    const skill = createTextInput(proficiency.skill, 'Skill', (value) => proficiency.skill = value, 64);
    skill.setAttribute('list', 'skill-options');
    if (document.getElementById('skill-options') === null) {
        const list = create('datalist');
        list.id = 'skill-options';
        SKILLS.forEach((code) => list.appendChild(create('option', '', code)));
        document.body.appendChild(list);
    }

    const level = createNumberSelect(PROFICIENCY_LEVELS, proficiency.level, (value) => proficiency.level = value);
    const row = create('div', 'template-resistance');
    row.append(skill, level, createRemoveButton(remove));
    return row;
}

/**
 * A select of the resources traits give, by their code, including those of the trait being edited. The options are
 * filled in again when it is opened, so resources named since show up
 */
function buildResourceSelect(code: string, draft: TraitDraft,
                             onChange: (code: string, name: string) => void): HTMLSelectElement {
    const select = create('select', 'resource-select');
    select.required = true;

    const fill = () => {
        const known = knownResources(draft.resources);
        const chosen = select.value || code;
        const placeholder = create('option', '', known.size === 0 ? 'No resources yet' : 'Resource...');
        placeholder.value = '';
        placeholder.disabled = true;
        const options = [...known].map(([value, name]) => {
            const option = create('option', '', name);
            option.value = value;
            return option;
        });
        // A resource that no trait gives any more stays chosen, so it isn't lost without notice
        if (chosen !== '' && !known.has(chosen)) {
            const option = create('option', '', `${chosen} (not given by any trait)`);
            option.value = chosen;
            options.unshift(option);
        }
        select.replaceChildren(placeholder, ...options);
        select.value = chosen;
    };
    fill();
    select.addEventListener('focus', fill);
    select.addEventListener('mousedown', fill);
    select.addEventListener('change', () => onChange(select.value, select.selectedOptions[0]?.textContent ?? ''));
    return select;
}

/**
 * A resource the trait gives, with its name, cap and when it recharges, or a resource given by another trait that it
 * increases by an amount
 */
function buildResourceRow(resource: TraitResource, draft: TraitDraft, remove: () => void): HTMLElement {
    const fields = create('div', 'contents');
    const renderFields = () => {
        fields.replaceChildren(...(resource.increase ? buildIncreaseFields(resource, draft) : buildGiveFields(resource)));
    };

    const mode = createNumberSelect(RESOURCE_MODES, Number(resource.increase), (value) => {
        resource.increase = value === 1;
        // An increase picks a resource rather than naming one, so what was typed doesn't carry over
        resource.name = '';
        delete resource.code;
        renderFields();
    });
    mode.title = 'Give a resource of its own, or increase a resource another trait gives';
    mode.classList.add('resource-mode');
    renderFields();

    const row = create('div', 'template-resistance');
    row.dataset.dusk = 'resource-row';
    row.append(mode, fields, createRemoveButton(remove));
    return row;
}

function buildGiveFields(resource: TraitResource): HTMLElement[] {
    const name = createTextInput(resource.name, 'Name', (value) => {
        resource.name = value;
        delete resource.code;
    }, 64);
    const cap = createTextInput(resource.cap_formula, 'Resource cap', (value) => resource.cap_formula = value);
    attachAutofill(cap, true);
    const interval = createNumberSelect(RECHARGE_INTERVALS, resource.recharge_interval,
        (value) => resource.recharge_interval = value);
    return [name, cap, interval];
}

function buildIncreaseFields(resource: TraitResource, draft: TraitDraft): HTMLElement[] {
    const amount = createTextInput(resource.cap_formula, 'Amount', (value) => resource.cap_formula = value);
    amount.title = 'How much the resource is increased by';
    attachAutofill(amount, true);

    const code = resource.name.trim() === '' ? '' : codeOfResource(resource);
    const chosen = buildResourceSelect(code, draft, (value, name) => {
        resource.code = value;
        resource.name = name;
    });
    return [chosen, create('span', 'text-gray-500 text-sm', 'by'), amount];
}

function buildActionRow(action: ActionDraft, draft: TraitDraft, remove: () => void): HTMLElement {
    // Only reactions have a trigger, which is made when the action becomes one
    const trigger = create('div');
    const showTrigger = () => {
        if (action.type !== REACTION) {
            trigger.replaceChildren();
            return;
        }
        action.trigger ??= newTrigger();
        if (trigger.childElementCount === 0) trigger.appendChild(buildTriggerEditor(action.trigger));
    };

    const legendaryCost = buildLegendaryCostInput(action);
    const showLegendaryCost = () => {
        legendaryCost.style.display = action.type === LEGENDARY ? '' : 'none';
    };

    const type = createNumberSelect(ACTION_TYPES, action.type, (value) => {
        action.type = value;
        showTrigger();
        showLegendaryCost();
    });
    const top = create('div', 'template-resistance');
    top.append(
        createTextInput(action.name, 'Action name', (value) => action.name = value, 64),
        type,
        createRemoveButton(remove),
    );
    showTrigger();
    showLegendaryCost();

    const row = create('div', 'trait-action');
    row.append(
        top,
        trigger,
        legendaryCost,
        buildUsageEditor(action),
        buildDescriptionInput(action.description, 2, (value) => action.description = value),
        buildCostsEditor(action, draft),
        buildEffectsFold(action, draft),
    );
    return row;
}

/** How many of the creature's legendary actions a legendary action spends */
function buildLegendaryCostInput(action: ActionDraft): HTMLElement {
    const cost = createNumberInput(action.legendary_cost,
        (value) => action.legendary_cost = Math.max(1, Math.round(value ?? 0) || 1), 1, 10);
    cost.classList.add('action-usage-number');
    cost.required = true;
    cost.title = "How many of the creature's legendary actions it spends";

    const element = create('label', 'action-usage');
    element.append(create('span', 'text-gray-500', 'Costs'), cost, create('span', 'text-gray-500', 'legendary actions'));
    return element;
}

/** The resources an action spends, each an amount of a resource, which it can't be used without */
function buildCostsEditor(action: ActionDraft, draft: TraitDraft): HTMLElement {
    const rows = create('div', 'flex flex-col gap-1');
    const addRow = (cost: Cost) => {
        const amount = createTextInput(cost.formula, 'Amount', (value) => cost.formula = value);
        amount.classList.add('action-cost-amount');
        amount.title = 'How much of the resource the action spends';
        attachAutofill(amount, true);

        const row = create('div', 'template-resistance');
        row.dataset.dusk = 'action-cost';
        row.append(
            create('span', 'text-gray-500 text-sm', 'Costs'),
            amount,
            buildResourceSelect(cost.resource, draft, (code) => cost.resource = code),
            createRemoveButton(() => {
                action.costs.splice(action.costs.indexOf(cost), 1);
                row.remove();
            }),
        );
        rows.appendChild(row);
        return row;
    };
    action.costs.forEach(addRow);

    const add = create('button', 'interactive px-2 text-sm self-start', '+ Resource cost');
    add.type = 'button';
    add.title = "Make the action spend a resource, without which it can't be used";
    add.addEventListener('click', () => {
        const cost = {resource: '', formula: '1'};
        action.costs.push(cost);
        addRow(cost).querySelector('select')?.focus();
    });

    const element = create('div', 'action-costs');
    element.append(rows, add);
    return element;
}

/** What the action does, which folds open below it and is read out in the summary while it is closed */
function buildEffectsFold(action: ActionDraft, draft: TraitDraft): HTMLElement {
    const title = create('span', 'action-effects-title');
    const text = create('span', 'action-effects-text');
    const summary = create('summary', 'action-effects-summary');
    summary.append(title, text);

    const fold = create('details', 'action-effects');
    fold.dataset.dusk = 'action-effects';
    fold.append(summary, buildEffectsEditor(action.effects, {
        self: action.key,
        siblings: draft.actions,
        traitUuid: draft.uuid,
        isReaction: () => action.type === REACTION,
    }));

    const refresh = () => {
        const count = countEffects(action.effects);
        title.textContent = count === 0 ? 'Effects' : `Effects (${count})`;
        text.replaceChildren(...richText(count === 0
            ? 'none yet'
            : describeEffects(action.effects, inTrait(getDraft(state.selected), draft.uuid), draft.actions)));
    };
    for (const event of ['input', 'change', 'effectschange']) {
        fold.addEventListener(event, refresh);
    }
    refresh();
    return fold;
}

/** Checks the variables of a trait being edited, returning what is wrong with them or null when nothing is */
function validateVariables(variables: VariableDraft[]): string | null {
    const builtIn = new Set(state.variables.flatMap((variable) => variable.names));
    const seen = new Set<string>();

    for (const variable of variables) {
        const label = variable.name.trim() || 'A variable';
        if (variable.name.trim() === '') return 'Every variable needs a name';
        if (!CODE_PATTERN.test(variable.code)) {
            return `The code of ${label} must start with a letter, and only have letters, digits and underscores`;
        }
        if (builtIn.has(variable.code)) return `${variable.code} is already a variable, so ${label} needs another code`;
        if (seen.has(variable.code)) return `Two variables share the code ${variable.code}`;
        seen.add(variable.code);
    }
    return null;
}

async function saveTrait(): Promise<void> {
    if (editing === null) return;

    const draft = editing;
    const name = draft.name.trim();
    if (name === '') return;

    const error = validateVariables(draft.variables);
    if (error !== null) {
        toast(error);
        return;
    }

    // Checked before saving, as the trait's own resources are known once it is saved
    const known = knownResources();
    const givesNewResource = draft.resources.some((resource) =>
        !resource.increase && resource.name.trim() !== '' && !known.has(codeOfResource(resource)));

    const url = draft.uuid === null ? `${state.apiUrl}/trait/create` : `${state.apiUrl}/trait/${draft.uuid}/edit`;
    const data = await postCompendium(url, JSON.stringify({
        name,
        description: draft.description,
        statblock_uuid: draft.uuid === null && draft.unique ? state.selected : null,
        variables: draft.variables.map(({type, name, code}) => ({type, name, code})),
        stats: draft.stats,
        rolls: draft.rolls,
        proficiencies: draft.proficiencies,
        resources: draft.resources,
        actions: draft.actions.map((action) => ({...action, trigger: action.type === REACTION ? action.trigger : null})),
        resistances: draft.resistances,
    }));
    if (data === null) return;

    // New traits, and traits that give a new resource, are given to the open creature straight away
    const open = getOpenTraits();
    if (open !== null && (draft.uuid === null || givesNewResource) && !open.includes(data.uuid)) toggleTrait(data.uuid);

    editing = null;
    selected = data.uuid;
    renderTraitModal();
}
