import {Creature, EffectKind, EffectNode, isListed, RollKind, state} from "./state";
import {attachAutofill, describeFormula} from "./variables";
import {create, createNumberInput, createSelect, formatCode} from "./dom";

/**
 * What an action does, as a tree of effects. An effect deals damage, heals, gives a condition, triggers another action,
 * or makes a roll whose results branch into effects of their own, rolls included
 */

//| Kinds

/** How deep effects can branch, counting the effects of the action itself as the first level. Kept in line with the server */
const MAX_DEPTH = 6;

const KIND_LABELS: Record<EffectKind, string> = {
    damage: 'Damage',
    heal: 'Healing',
    condition: 'Condition',
    trigger: 'Trigger action',
    modify_roll: 'Change the roll',
    half_damage: 'Half damage',
    attack: 'Attack roll',
    saving_throw: 'Saving throw',
    check: 'Check',
    opposed_check: 'Opposed check',
};

/** What can be added, grouped as in the dropdown that adds them */
const ADD_GROUPS: [string, EffectKind[]][] = [
    ['Rolls', ['attack', 'saving_throw', 'check', 'opposed_check']],
    ['Direct effect', ['damage', 'heal', 'condition', 'trigger']],
    ['Saving throw', ['half_damage']],
    ['Reaction', ['modify_roll']],
];

/** What a reaction can change about the roll that triggered it, with the kind of value each needs */
const MODIFIERS: {code: string, label: string, needs: 'formula' | 'percent' | 'resistance' | null, placeholder?: string}[] = [
    {code: 'DISADVANTAGE', label: 'Disadvantage', needs: null},
    {code: 'ADVANTAGE', label: 'Advantage', needs: null},
    {code: 'ROLL_BONUS', label: 'Bonus to the roll', needs: 'formula', placeholder: '1d4, or -1d4 to take off'},
    {code: 'AC_BONUS', label: 'Bonus to AC', needs: 'formula', placeholder: '5, or -2 to take off'},
    {code: 'REROLL', label: 'Reroll', needs: null},
    {code: 'DAMAGE_REDUCTION', label: 'Damage reduction (flat)', needs: 'formula', placeholder: '1d10+DEX'},
    {code: 'DAMAGE_PERCENT', label: 'Damage reduction (%)', needs: 'percent'},
    {code: 'RESISTANCE', label: 'Resistance change', needs: 'resistance'},
    {code: 'NEGATE', label: 'Negate it', needs: null},
];

/** How many stages a resistance change can be at most, either way. Kept in line with the server */
const MAX_STAGES = 6;

/** The groups damage elements are listed in. Elements in no group are listed after them, under "Other" */
const ELEMENT_GROUPS: [string, string[]][] = [
    ['Physical', ['BLUDGEONING', 'SLASHING', 'PIERCING', 'FORCE']],
    ['Elemental', ['FIRE', 'COLD', 'LIGHTNING', 'THUNDER', 'POISON', 'ACID']],
    ['Esoteric', ['PSYCHIC', 'RADIANT', 'NECROTIC']],
];

/** The known elements by their group, in the order they are listed */
function elementGroups(): [string, string[]][] {
    const grouped = ELEMENT_GROUPS.map(([group, codes]): [string, string[]] => [group, codes.filter((code) => state.elements.includes(code))]);
    const listed = new Set(ELEMENT_GROUPS.flatMap(([, codes]) => codes));
    grouped.push(['Other', state.elements.filter((code) => !listed.has(code))]);
    return grouped.filter(([, codes]) => codes.length > 0);
}

/** The elements in the order they are listed, which is also the order in which several are named */
function orderedElements(): string[] {
    return elementGroups().flatMap(([, codes]) => codes);
}

const ROLL_KINDS: RollKind[] = ['attack', 'saving_throw', 'check', 'opposed_check'];

type RollEffect = EffectNode & {kind: RollKind};

function isRoll(kind: EffectKind): kind is RollKind {
    return (ROLL_KINDS as string[]).includes(kind);
}

/** The result type of the effects of a roll that happen whatever its result */
const ALWAYS = '-1';

interface RollResult {
    /** The result type the server stores it under */
    type: string,
    /** The label of its branch in the editor */
    label: string,
    /** The label in a description */
    short: string,
}

/** The results of each kind of roll. The usual one comes first, as it is picked when adding a result */
const RESULTS: Record<RollKind, RollResult[]> = {
    attack: [
        {type: '1', label: 'On a hit', short: 'Hit'},
        {type: '0', label: 'On a miss', short: 'Miss'},
        {type: '2', label: 'On a critical hit', short: 'Critical hit'},
        {type: ALWAYS, label: 'Always', short: 'Hit or miss'},
    ],
    saving_throw: [
        {type: '0', label: 'On a failed save', short: 'Failed save'},
        {type: '1', label: 'On a successful save', short: 'Successful save'},
        {type: ALWAYS, label: 'Always', short: 'Either way'},
    ],
    check: [
        {type: '1', label: 'On a success', short: 'Success'},
        {type: '0', label: 'On a failure', short: 'Failure'},
        {type: ALWAYS, label: 'Always', short: 'Either way'},
    ],
    opposed_check: [
        {type: '1', label: 'If the initiator wins', short: 'Win'},
        {type: '0', label: 'If the opposer wins', short: 'Loss'},
        {type: ALWAYS, label: 'Always', short: 'Either way'},
    ],
};

/** The result type of a successful saving throw, which is where half damage can be added */
const SAVE_SUCCEEDED = '1';

/**
 * How long a condition can last, by the duration the server stores. Durations with a unit last a number of them, which
 * is filled in beside the duration
 */
const DURATIONS: {value: number, label: string, unit?: string}[] = [
    {value: 1, label: 'until the start of its next turn'},
    {value: 2, label: 'until the end of its next turn'},
    {value: 3, label: "until the start of the source's next turn"},
    {value: 4, label: "until the end of the source's next turn"},
    {value: 5, label: 'for a number of rounds', unit: 'round'},
    {value: 6, label: 'for a number of minutes', unit: 'minute'},
    {value: 7, label: 'for a number of hours', unit: 'hour'},
    {value: 0, label: 'until removed'},
];

const STATS = ['STRENGTH', 'DEXTERITY', 'CONSTITUTION', 'INTELLIGENCE', 'WISDOM', 'CHARISMA'];

/** The fields of effects that hold text */
type TextField = 'formula' | 'name' | 'tags' | 'dc_formula' | 'stat' | 'check' | 'initiator_check_formula' | 'opposer_check_formula';

interface FieldSpec {
    field: TextField,
    /** The short label shown in front of the field, if any */
    label: string,
    placeholder?: string,
    /** Formulas suggest variables as they are typed */
    formula?: boolean,
    maxLength?: number,
    /** Makes the field a choice between these codes */
    options?: string[],
    /** Fields that follow each other with the same group are kept side by side when the line wraps */
    group?: string,
}

/** The fields every roll of a kind shows, in order */
const ROLL_FIELDS: Record<RollKind, FieldSpec[]> = {
    attack: [{field: 'formula', label: 'to hit', placeholder: 'STR+PROF', formula: true}],
    saving_throw: [
        {field: 'stat', label: '', options: STATS},
        {field: 'dc_formula', label: 'DC', placeholder: '8+PROF+CON', formula: true},
        {field: 'name', label: 'name', placeholder: 'Name', maxLength: 64, group: 'naming'},
        {field: 'tags', label: 'tags', placeholder: 'magical', group: 'naming'},
    ],
    check: [{field: 'check', label: '', placeholder: 'DEX+PROF', formula: true}],
    opposed_check: [
        {field: 'initiator_check_formula', label: '', placeholder: 'STR+PROF', formula: true},
        {field: 'opposer_check_formula', label: 'vs', placeholder: 'STR', formula: true},
    ],
};

/** The fields a roll only shows once they are added or have a value */
const OPTIONAL_FIELDS: Record<RollKind, FieldSpec[]> = {
    attack: [
        {field: 'tags', label: 'tags', placeholder: 'melee, weapon'},
        {field: 'name', label: 'name', placeholder: 'Name', maxLength: 64},
    ],
    saving_throw: [],
    check: [{field: 'tags', label: 'tags', placeholder: 'athletics'}],
    opposed_check: [{field: 'tags', label: 'tags', placeholder: 'grapple'}],
};

function capitalize(text: string): string {
    return text.charAt(0).toUpperCase() + text.slice(1);
}

//| Actions

/** An action an effect can trigger, by its key and name */
export interface ActionRef {
    key: string,
    name: string,
}

/** What the effects of an action can trigger */
export interface EffectsContext {
    /** The key of the action whose effects are edited, which can't trigger itself */
    self: string,
    /** The actions of the trait being edited */
    siblings: ActionRef[],
    /** The uuid of the trait being edited, whose saved actions are left out in favour of the siblings */
    traitUuid: string | null,
    /** Whether the action is a reaction, which can change the roll that triggered it. Asked each time, as its type can change */
    isReaction?: () => boolean,
}

/** The actions an effect can trigger, grouped by the trait they belong to */
function triggerOptions(context: EffectsContext): {group: string, actions: ActionRef[]}[] {
    const groups: {group: string, actions: ActionRef[]}[] = [];
    const own = context.siblings.filter((action) => action.key !== context.self);
    if (own.length > 0) groups.push({group: 'This trait', actions: own.map(({key, name}) => ({key, name}))});

    for (const trait of state.compendium.traits) {
        if (trait.actions.length === 0 || trait.uuid === context.traitUuid || !isListed(trait)) continue;
        groups.push({group: trait.name, actions: trait.actions.map((action) => ({key: action.uuid, name: action.name}))});
    }
    return groups;
}

/** Gets the name of an action by its key, which is its uuid unless it is a new action of the trait being edited */
function actionName(key: string | undefined, siblings: ActionRef[]): string | null {
    if (!key) return null;
    const sibling = siblings.find((action) => action.key === key);
    if (sibling !== undefined) return sibling.name.trim() || 'an unnamed action';

    for (const trait of state.compendium.traits) {
        const action = trait.actions.find((other) => other.uuid === key);
        if (action !== undefined) return action.name;
    }
    return null;
}

//| Effects

/** Makes a new effect of a kind */
function makeEffect(kind: EffectKind, context: EffectsContext): EffectNode {
    switch (kind) {
        case 'damage':
            // Damage without an element is true damage
            return {kind, formula: '', element: ''};
        case 'heal':
            return {kind, formula: ''};
        case 'condition':
            return {kind, condition: state.conditions[0] ?? '', duration: DURATIONS[0].value, duration_amount: null};
        case 'trigger':
            return {kind, action: triggerOptions(context)[0]?.actions[0]?.key ?? ''};
        case 'modify_roll':
            return {kind, modifier: MODIFIERS[0].code, formula: '', element: '', amount: null};
        case 'half_damage':
            return {kind};
    }

    // New rolls start with their usual result, such as "On a hit" for an attack, ready to fill in
    const effect: EffectNode = {kind, results: {[RESULTS[kind][0].type]: []}};
    for (const spec of [...ROLL_FIELDS[kind], ...OPTIONAL_FIELDS[kind]]) {
        effect[spec.field] = spec.options?.[0] ?? '';
    }
    return effect;
}

/** Copies effects, so they can be edited without changing the originals until they are saved */
export function copyEffects(effects: EffectNode[]): EffectNode[] {
    return JSON.parse(JSON.stringify(effects ?? []));
}

/** Counts effects, including those of the results of their rolls */
export function countEffects(effects: EffectNode[]): number {
    return effects.reduce((count, effect) => count + 1
        + Object.values(effect.results ?? {}).reduce((sum, list) => sum + countEffects(list), 0), 0);
}

/** Tells the editor that effects were added, removed or moved, which input events do not cover */
function announce(element: HTMLElement): void {
    element.dispatchEvent(new CustomEvent('effectschange', {bubbles: true}));
}

//| Editor

/**
 * Builds the editor of the effects of an action, which changes them as they are edited. Besides the input and change
 * events of its fields, it sends an "effectschange" event when effects are added, removed or moved
 */
export function buildEffectsEditor(effects: EffectNode[], context: EffectsContext): HTMLElement {
    const editor = buildList(effects, 1, context, false);
    editor.classList.add('effects-editor');
    return editor;
}

/**
 * Builds a list of effects with a dropdown below it to add more. Effects are added, moved and removed without redrawing
 * the list, so focus is kept
 * @param depth How deep the list is, the effects of the action itself being the first level
 * @param isSuccessfulSave Whether the list is what happens on a successful saving throw, which can halve the damage
 */
function buildList(effects: EffectNode[], depth: number, context: EffectsContext, isSuccessfulSave: boolean): HTMLElement {
    const options = () => kindOptions(depth, context, isSuccessfulSave && !effects.some((effect) => effect.kind === 'half_damage'));
    const list = create('div', 'effect-list');
    const items = create('div', 'effect-items');

    const moveButton = (card: Element, direction: 'up' | 'down') =>
        card.querySelector<HTMLButtonElement>(`:scope > .effect-head [data-move="${direction}"]`)!;
    const refreshMoveButtons = () => {
        Array.from(items.children).forEach((card, index) => {
            moveButton(card, 'up').disabled = index === 0;
            moveButton(card, 'down').disabled = index === items.childElementCount - 1;
        });
    };

    const append = (effect: EffectNode, fresh: boolean) => {
        const card = buildCard(effect, depth, fresh, context, {
            move: (offset) => {
                const index = effects.indexOf(effect);
                const target = index + offset;
                if (target < 0 || target >= effects.length) return;

                effects.splice(index, 1);
                effects.splice(target, 0, effect);
                if (offset < 0) items.insertBefore(card, card.previousElementSibling);
                else items.insertBefore(card.nextElementSibling!, card);
                refreshMoveButtons();
                announce(list);
                moveButton(card, offset < 0 ? 'up' : 'down').focus();
            },
            remove: () => {
                effects.splice(effects.indexOf(effect), 1);
                card.remove();
                refreshMoveButtons();
                adder.refresh(options());
                announce(list);
                adder.querySelector('select')?.focus();
            },
        });
        items.appendChild(card);
        return card;
    };

    effects.forEach((effect) => append(effect, false));
    refreshMoveButtons();

    const adder = buildAddRow('Add effect', 'The kind of effect to add', 'effect-add', options(), (kind) => {
        const effect = makeEffect(kind as EffectKind, context);
        effects.push(effect);
        const card = append(effect, true);
        refreshMoveButtons();
        adder.refresh(options());
        announce(list);
        card.querySelector<HTMLElement>('input, select')?.focus();
    });

    // Whether the action is a reaction can change while it is edited, so the options are checked before choosing
    const select = adder.querySelector('select')!;
    for (const event of ['mouseenter', 'focus']) {
        select.addEventListener(event, () => adder.refresh(options()));
    }

    list.append(items, adder);
    return list;
}

/** A choice in a dropdown that adds something */
interface AddOption {
    value: string,
    label: string,
    group?: string,
}

/**
 * The kinds of effect that can be added to a list. Rolls are left out where they would branch too deep, roll changes
 * outside reactions, and half damage outside a successful saving throw
 * @param halvable Whether half damage can be added, which a successful saving throw can do once
 */
function kindOptions(depth: number, context: EffectsContext, halvable: boolean): AddOption[] {
    return ADD_GROUPS.flatMap(([group, kinds]) => kinds
        .filter((kind) => !(isRoll(kind) && depth >= MAX_DEPTH))
        .filter((kind) => kind !== 'modify_roll' || (context.isReaction?.() ?? false))
        .filter((kind) => kind !== 'half_damage' || halvable)
        .map((kind) => ({value: kind, label: KIND_LABELS[kind], group})));
}

type AddRow = HTMLElement & {refresh: (options: AddOption[]) => void};

/**
 * Builds a dropdown with a button that adds what is chosen. The choice stays after adding, so the same thing can be
 * added again with one click. The row hides itself when refreshed with nothing left to add
 */
function buildAddRow(text: string, title: string, dusk: string, options: AddOption[], add: (value: string) => void): AddRow {
    const row = create('div', 'effect-add-row') as unknown as AddRow;
    const select = create('select');
    select.title = title;
    select.dataset.dusk = `${dusk}-choice`;

    const button = create('button', 'effect-add-button', `+ ${text}`);
    button.type = 'button';
    button.dataset.dusk = dusk;
    button.addEventListener('click', () => {
        if (select.value !== '') add(select.value);
    });

    row.refresh = (choices: AddOption[]) => {
        const previous = select.value;
        select.replaceChildren(...groupedOptions(choices));
        if (choices.some((choice) => choice.value === previous)) select.value = previous;
        row.hidden = choices.length === 0;
    };
    row.refresh(options);

    row.append(select, button);
    return row;
}

/** Builds the options of a dropdown, putting those with a group in an optgroup */
function groupedOptions(choices: AddOption[]): HTMLElement[] {
    const groups = new Map<string, HTMLOptGroupElement>();
    const children: HTMLElement[] = [];
    for (const {value, label, group} of choices) {
        const option = create('option', '', label);
        option.value = value;
        if (group === undefined) {
            children.push(option);
            continue;
        }
        if (!groups.has(group)) {
            const optgroup = create('optgroup');
            optgroup.label = group;
            groups.set(group, optgroup);
            children.push(optgroup);
        }
        groups.get(group)!.appendChild(option);
    }
    return children;
}

//| Effect cards

interface CardControls {
    move: (offset: number) => void,
    remove: () => void,
}

/**
 * Builds an effect: a line with its kind, its fields and buttons to move or remove it. Below it, a roll lists its
 * results and damage the elements to choose from
 * @param fresh Whether the effect was just added, which opens what still needs choosing
 */
function buildCard(effect: EffectNode, depth: number, fresh: boolean, context: EffectsContext, controls: CardControls): HTMLElement {
    const card = create('div', `effect-node effect-${effect.kind}`);
    card.dataset.dusk = `effect-${effect.kind}`;

    const head = create('div', 'effect-head');
    head.appendChild(create('span', 'effect-kind', KIND_LABELS[effect.kind]));
    card.appendChild(head);

    switch (effect.kind) {
        case 'damage': {
            head.appendChild(buildField(effect, {field: 'formula', label: '', formula: true, placeholder: '2d6+STR'}));
            const [toggle, chips] = buildElementPicker(effect, fresh);
            head.appendChild(toggle);
            card.appendChild(chips);
            break;
        }
        case 'heal':
            head.appendChild(buildField(effect, {field: 'formula', label: '', formula: true, placeholder: '1d8+WIS'}));
            break;
        case 'condition':
            buildCondition(effect, head);
            break;
        case 'trigger':
            head.appendChild(buildActionSelect(effect, context));
            break;
        case 'modify_roll':
            buildModifier(effect, head);
            break;
        case 'half_damage':
            head.appendChild(create('span', 'effect-note', 'of the damage of a failed save'));
            break;
        default:
            buildRoll(effect as RollEffect, depth, context, head, card);
    }

    head.appendChild(buildTools(controls));
    return card;
}

/** Builds the buttons that move an effect up or down or remove it */
function buildTools(controls: CardControls): HTMLElement {
    const tools = create('div', 'effect-tools');
    const button = (text: string, title: string, onClick: () => void, className = '') => {
        const element = create('button', className, text);
        element.type = 'button';
        element.title = title;
        element.setAttribute('aria-label', title);
        element.addEventListener('click', onClick);
        return element;
    };

    const up = button('↑', 'Move up', () => controls.move(-1));
    up.dataset.move = 'up';
    const down = button('↓', 'Move down', () => controls.move(1));
    down.dataset.move = 'down';
    tools.append(up, down, button('×', 'Remove', controls.remove, 'effect-remove'));
    return tools;
}

/** Creates the small × button that removes a field or result of a roll */
function createFieldRemoveButton(title: string, remove: (event: MouseEvent) => void): HTMLButtonElement {
    const button = create('button', 'effect-field-remove', '×');
    button.type = 'button';
    button.title = title;
    button.addEventListener('click', remove);
    return button;
}

/** Builds a text field or a choice between codes, with its short label in front of it if it has one */
function buildField(effect: EffectNode, spec: FieldSpec): HTMLElement {
    const input = spec.options ? buildCodeSelect(effect, spec, spec.options) : buildTextField(effect, spec);
    input.dataset.dusk = `effect-${spec.field}`;
    input.title = spec.label || spec.placeholder || '';

    if (spec.label === '') {
        input.classList.add('effect-field');
        return input;
    }
    const field = create('label', 'effect-field');
    field.append(create('span', '', spec.label), input);
    return field;
}

function buildCodeSelect(effect: EffectNode, spec: FieldSpec, codes: string[]): HTMLSelectElement {
    const select = createSelect(codes.map((code) => [code, formatCode(code)]), effect[spec.field] || codes[0]);
    select.addEventListener('change', () => effect[spec.field] = select.value);
    return select;
}

/** Builds a text field, which unlike the shared text input is not required */
function buildTextField(effect: EffectNode, spec: FieldSpec): HTMLInputElement {
    const input = create('input', 'underlined');
    input.type = 'text';
    input.maxLength = spec.maxLength ?? 255;
    input.placeholder = spec.placeholder ?? '';
    input.value = effect[spec.field] ?? '';
    if (spec.formula) attachAutofill(input, true);
    input.addEventListener('input', () => effect[spec.field] = input.value);
    return input;
}

//| Rolls

/**
 * Builds the fields of a roll into its line, and below it the results it branches into. Results and optional fields
 * are added through a dropdown underneath, so a roll only shows what it uses
 */
function buildRoll(effect: RollEffect, depth: number, context: EffectsContext, head: HTMLElement, card: HTMLElement): void {
    const results = effect.results ??= {};
    buildRollFields(effect, head);

    // Optional fields each get their own slot in the line, so they stay in order however they are added
    const optional = OPTIONAL_FIELDS[effect.kind].map((spec) => {
        const slot = create('span', 'contents');
        head.appendChild(slot);
        return {spec, slot};
    });
    const showField = (spec: FieldSpec, slot: HTMLElement) => {
        const field = buildField(effect, spec);
        field.appendChild(createFieldRemoveButton(`Remove the ${spec.label}`, () => {
            effect[spec.field] = '';
            slot.replaceChildren();
            refreshAdder();
            announce(head);
        }));
        slot.replaceChildren(field);
        return field;
    };
    optional.filter(({spec}) => (effect[spec.field] ?? '') !== '').forEach(({spec, slot}) => showField(spec, slot));

    // Results are listed in their own order, whatever order they are added in
    const branches = create('div', 'effect-branches');
    const branchElements = new Map<string, HTMLElement>();
    const refreshBranches = () => {
        branches.replaceChildren(...RESULTS[effect.kind]
            .map((result) => branchElements.get(result.type))
            .filter((element) => element !== undefined));
    };
    const showBranch = (result: RollResult, open: boolean) => {
        const branch = buildBranch(effect, result, depth, context, open, () => {
            delete results[result.type];
            branchElements.delete(result.type);
            refreshBranches();
            refreshAdder();
            announce(card);
        });
        branchElements.set(result.type, branch);
        refreshBranches();
        return branch;
    };
    RESULTS[effect.kind].filter((result) => results[result.type] !== undefined).forEach((result) => showBranch(result, false));

    const adderOptions = (): AddOption[] => [
        ...RESULTS[effect.kind]
            .filter((result) => results[result.type] === undefined)
            .map((result) => ({value: `result:${result.type}`, label: result.label, group: 'Result'})),
        ...optional
            .filter(({slot}) => slot.childElementCount === 0)
            .map(({spec}) => ({value: `field:${spec.field}`, label: capitalize(spec.label), group: 'Field'})),
    ];
    const adder = buildAddRow('Add', 'The result or field to add', 'effect-result-add', [], (value) => {
        const [what, key] = value.split(':');
        if (what === 'result') {
            const result = RESULTS[effect.kind].find((other) => other.type === key)!;
            showBranch(result, true).querySelector<HTMLElement>('.effect-add-row select')?.focus();
        } else {
            const entry = optional.find(({spec}) => spec.field === key)!;
            showField(entry.spec, entry.slot).querySelector('input')?.focus();
        }
        refreshAdder();
        announce(card);
    });
    adder.classList.add('effect-result-row');
    const refreshAdder = () => adder.refresh(adderOptions());
    refreshAdder();

    card.append(branches, adder);
}

/** Builds the fields every roll of a kind shows into its line, keeping grouped fields side by side */
function buildRollFields(effect: RollEffect, head: HTMLElement): void {
    let groupName: string | undefined = undefined;
    let parent: HTMLElement = head;
    for (const spec of ROLL_FIELDS[effect.kind]) {
        if (spec.group !== groupName) {
            groupName = spec.group;
            parent = head;
            if (groupName !== undefined) {
                parent = create('span', 'effect-field-group');
                head.appendChild(parent);
            }
        }
        parent.appendChild(buildField(effect, spec));
    }
}

/**
 * Builds a result of a roll, which folds open to its effects. Folded, it reads out what it does
 * @param open Whether to open it, which it also is while it has no effects
 * @param remove Called when the result is removed
 */
function buildBranch(effect: RollEffect, result: RollResult, depth: number, context: EffectsContext, open: boolean, remove: () => void): HTMLElement {
    const effects = effect.results![result.type] ??= [];

    const branch = create('details', 'effect-branch');
    branch.dataset.dusk = `effect-branch-${result.type}`;
    branch.open = open || effects.length === 0;

    const summary = create('summary', 'effect-branch-head');
    const text = create('span', 'effect-branch-text');
    const removeButton = createFieldRemoveButton(`Remove what happens ${result.label.toLowerCase()}`, (event) => {
        // The button sits in the summary, which would fold the result as well
        event.preventDefault();
        if (effects.length > 0 && !confirm(`Remove what happens ${result.label.toLowerCase()}?`)) return;
        remove();
    });
    summary.append(create('span', 'effect-branch-label', result.label), text, removeButton);

    const describe = () => {
        text.textContent = effects.length === 0 ? 'nothing yet'
            : effects.map((child) => describeEffect(child, null, context.siblings, 1)).join(', and ');
    };
    for (const event of ['input', 'change', 'effectschange']) {
        branch.addEventListener(event, describe);
    }
    describe();

    const isSuccessfulSave = effect.kind === 'saving_throw' && result.type === SAVE_SUCCEEDED;
    branch.append(summary, buildList(effects, depth + 1, context, isSuccessfulSave));
    return branch;
}

//| Other effects

/** Builds the choice of a condition and how long it lasts into the line of the effect giving it */
function buildCondition(effect: EffectNode, head: HTMLElement): void {
    const condition = createSelect(
        state.conditions.map((code) => [code, formatCode(code)]),
        effect.condition || state.conditions[0] || '',
        'effect-field',
    );
    condition.dataset.dusk = 'effect-condition';
    condition.title = 'Condition';
    condition.addEventListener('change', () => effect.condition = condition.value);

    const duration = createSelect(
        DURATIONS.map(({value, label}) => [value, label]),
        effect.duration ?? DURATIONS[0].value,
        'effect-field effect-duration',
    );
    duration.dataset.dusk = 'effect-duration';
    duration.title = 'How long it lasts';

    // Counted durations take a number, which starts at 1 when it is first needed
    const amount = createNumberInput(effect.duration_amount || 1, (value) => effect.duration_amount = value, 1, 1000);
    amount.classList.add('effect-amount');
    amount.required = true;
    amount.title = 'How many';
    amount.dataset.dusk = 'effect-duration-amount';

    const refresh = () => {
        const counted = DURATIONS.find((option) => option.value === effect.duration)?.unit !== undefined;
        amount.hidden = !counted;
        effect.duration_amount = counted ? Number(amount.value) || 1 : null;
    };
    duration.addEventListener('change', () => {
        effect.duration = Number(duration.value);
        refresh();
    });
    refresh();

    head.append(condition, duration, amount);
}

/** The amount a change to a roll starts with when it needs one: half the damage, or one stage of resistance */
function defaultAmount(modifier: string | undefined): number | null {
    const needs = MODIFIERS.find((option) => option.code === modifier)?.needs;
    return needs === 'percent' ? 50 : needs === 'resistance' ? 1 : null;
}

/**
 * Builds the choice of what a reaction changes about the roll that triggered it into the line of the effect, along with
 * the formula, percentage or resistance change it needs
 */
function buildModifier(effect: EffectNode, head: HTMLElement): void {
    effect.modifier ||= MODIFIERS[0].code;
    effect.amount ??= defaultAmount(effect.modifier);

    const select = createSelect(MODIFIERS.map(({code, label}) => [code, label]), effect.modifier, 'effect-field');
    select.dataset.dusk = 'effect-modifier';
    select.title = 'What changes about the roll that triggered the reaction';

    const fields = create('span', 'contents');
    const render = () => {
        const modifier = MODIFIERS.find((option) => option.code === effect.modifier) ?? MODIFIERS[0];
        switch (modifier.needs) {
            case null:
                fields.replaceChildren();
                break;
            case 'formula':
                fields.replaceChildren(buildField(effect, {field: 'formula', label: '', placeholder: modifier.placeholder, formula: true}));
                break;
            case 'percent':
                fields.replaceChildren(
                    buildModifierAmount(effect, 1, 100, 'The percentage of the damage that is taken off'),
                    create('span', 'text-gray-500 text-sm', '%'),
                );
                break;
            case 'resistance':
                fields.replaceChildren(
                    buildModifierAmount(effect, -MAX_STAGES, MAX_STAGES, 'How many stages the resistance changes by, negative to lower it'),
                    create('span', 'text-gray-500 text-sm', 'stages'),
                    buildResistanceElementSelect(effect),
                );
                break;
        }
    };

    select.addEventListener('change', () => {
        effect.modifier = select.value;
        // What was filled in for another change doesn't carry over
        effect.formula = '';
        effect.element = '';
        effect.amount = defaultAmount(effect.modifier);
        render();
        fields.querySelector<HTMLElement>('input, select')?.focus();
    });
    render();

    head.append(select, fields);
}

/** Builds the whole number a change to a roll needs, as a percentage or a number of resistance stages */
function buildModifierAmount(effect: EffectNode, min: number, max: number, title: string): HTMLInputElement {
    const amount = createNumberInput(effect.amount ?? null, (value) => effect.amount = value === null ? null : Math.round(value), min, max);
    amount.classList.add('effect-amount');
    amount.required = true;
    amount.title = title;
    amount.dataset.dusk = 'effect-modifier-amount';
    return amount;
}

/** Builds the choice of the element a resistance changes for. Without one, it is the element of the triggering damage */
function buildResistanceElementSelect(effect: EffectNode): HTMLSelectElement {
    const select = createSelect([
        ['', 'against the damage'],
        ...orderedElements().map((code): [string, string] => [code, `against ${code.toLowerCase()}`]),
    ], effect.element ?? '', 'effect-field');
    select.dataset.dusk = 'effect-modifier-element';
    select.title = 'The element the resistance changes for';
    select.addEventListener('change', () => effect.element = select.value);
    return select;
}

/** Builds the choice of the action an effect triggers, grouped by trait */
function buildActionSelect(effect: EffectNode, context: EffectsContext): HTMLSelectElement {
    const select = create('select', 'effect-field');
    select.dataset.dusk = 'effect-action';
    select.required = true;

    let shownSignature = '';
    const fill = () => {
        const groups = triggerOptions(context);

        // Replacing the options while the dropdown opens can close it, so they are only replaced when they changed
        const signature = JSON.stringify([effect.action, groups]);
        if (signature === shownSignature) return;
        shownSignature = signature;

        // An action that is gone stays listed, so it is clear the effect needs another one
        const children: HTMLElement[] = [];
        const known = groups.some((group) => group.actions.some((action) => action.key === effect.action));
        if (!known) {
            const text = groups.length === 0 ? 'No other actions to trigger' : effect.action ? 'A removed action' : 'Choose an action...';
            const placeholder = create('option', '', text);
            placeholder.value = '';
            placeholder.disabled = true;
            children.push(placeholder);
        }

        for (const {group, actions} of groups) {
            const optgroup = create('optgroup');
            optgroup.label = group;
            for (const action of actions) {
                const option = create('option', '', action.name.trim() || 'Unnamed action');
                option.value = action.key;
                optgroup.appendChild(option);
            }
            children.push(optgroup);
        }

        select.replaceChildren(...children);
        select.value = known ? effect.action! : '';
    };
    fill();

    // The names of the actions of the trait can change while it is edited, so the list is checked before it opens
    select.addEventListener('mouseenter', fill);
    select.addEventListener('focus', fill);
    select.addEventListener('change', () => effect.action = select.value);
    return select;
}

/**
 * Builds the elements of damage: a button showing what is chosen, which opens the elements to choose from by group.
 * Damage without an element is true damage, and damage of several elements lets the one used be chosen when it is dealt
 */
function buildElementPicker(effect: EffectNode, open: boolean): [HTMLButtonElement, HTMLElement] {
    const selected = new Set((effect.element ?? '').split(',').filter((code) => code !== ''));

    const toggle = create('button', 'effect-elements');
    toggle.type = 'button';
    toggle.dataset.dusk = 'effect-elements';
    const chips = create('div', 'effect-chips');

    const refresh = () => {
        const names = orderedElements().filter((code) => selected.has(code)).map((code) => code.toLowerCase());
        toggle.textContent = `${names.join(' or ') || 'true'} ${chips.hidden ? '▾' : '▴'}`;
        toggle.setAttribute('aria-expanded', String(!chips.hidden));
    };

    for (const [group, codes] of elementGroups()) {
        const row = create('div', 'effect-chip-group');
        row.appendChild(create('span', 'effect-chip-group-label', group));
        const list = create('div', 'statblock-chips');

        for (const code of codes) {
            const chip = create('button', 'statblock-chip statblock-chip-link', formatCode(code));
            chip.type = 'button';
            chip.dataset.dusk = `effect-element-${code.toLowerCase()}`;
            const showSelected = () => {
                chip.classList.toggle('active', selected.has(code));
                chip.setAttribute('aria-pressed', String(selected.has(code)));
            };
            showSelected();
            chip.addEventListener('click', () => {
                if (selected.has(code)) selected.delete(code); else selected.add(code);
                effect.element = orderedElements().filter((other) => selected.has(other)).join(',');
                showSelected();
                refresh();
                announce(chips);
            });
            list.appendChild(chip);
        }

        row.appendChild(list);
        chips.appendChild(row);
    }

    chips.hidden = !open;
    toggle.addEventListener('click', () => {
        chips.hidden = !chips.hidden;
        refresh();
    });
    refresh();
    return [toggle, chips];
}

//| Description

/**
 * Describes effects as sentences, such as "Attack roll, +5 to hit. Hit: 2d6+3 slashing damage." Variables are filled
 * in for the creature if there is one
 * @param siblings The actions of the trait being edited, to name new actions that are triggered
 */
export function describeEffects(effects: EffectNode[], creature: Creature | null, siblings: ActionRef[] = []): string {
    return effects.map((effect) => sentence(describeEffect(effect, creature, siblings, 0))).join(' ');
}

function sentence(text: string): string {
    const capitalized = capitalize(text.trim());
    return /[.!?]$/.test(capitalized) ? capitalized : `${capitalized}.`;
}

function describeEffect(effect: EffectNode, creature: Creature | null, siblings: ActionRef[], depth: number): string {
    switch (effect.kind) {
        case 'damage': {
            const elements = (effect.element ?? '').split(',').filter((code) => code !== '').map((code) => code.toLowerCase());
            return `${describeFormula(effect.formula ?? '', creature)} ${elements.length === 0 ? 'true' : elements.join(' or ')} damage`;
        }
        case 'heal':
            return `heals ${describeFormula(effect.formula ?? '', creature)} hit points`;
        case 'condition':
            return `${formatCode(effect.condition ?? '').toLowerCase()} ${describeDuration(effect)}`;
        case 'trigger':
            return `triggers ${actionName(effect.action, siblings) ?? 'a removed action'}`;
        case 'modify_roll':
            return describeModifier(effect, creature);
        case 'half_damage':
            return 'half as much damage';
    }

    const head = describeRollHead(effect as RollEffect, creature);
    const branches = RESULTS[effect.kind as RollKind]
        .filter((result) => (effect.results?.[result.type] ?? []).length > 0)
        .map((result) => {
            const effects = effect.results![result.type].map((child) => describeEffect(child, creature, siblings, depth + 1));
            return `${depth === 0 ? result.short : result.short.toLowerCase()}: ${effects.join(', and ')}`;
        });

    if (branches.length === 0) return head;
    // Results of the first level read as sentences of their own, and deeper ones are put between parentheses
    return depth === 0 ? `${sentence(head)} ${branches.map(sentence).join(' ')}` : `${head} (${branches.join('; ')})`;
}

/** Describes a roll without its results, such as "melee weapon attack roll, +5 to hit" */
function describeRollHead(effect: RollEffect, creature: Creature | null): string {
    const formula = (text?: string) => text?.trim() ? describeFormula(text, creature) : '?';
    const tags = (effect.tags ?? '').split(',').map((tag) => tag.trim().toLowerCase()).filter((tag) => tag !== '');
    const prefix = tags.length === 0 ? '' : `${tags.join(' ')} `;

    switch (effect.kind) {
        case 'attack':
            return `${prefix}attack roll, ${formula(effect.formula)} to hit`;
        case 'saving_throw':
            return `a DC ${formula(effect.dc_formula)} ${prefix}${formatCode(effect.stat ?? '')} saving throw`;
        case 'check':
            return `a ${prefix}check of ${formula(effect.check)}`;
        case 'opposed_check':
            return `an opposed ${prefix}check of ${formula(effect.initiator_check_formula)} against ${formula(effect.opposer_check_formula)}`;
    }
}

/** Describes what a reaction changes about the roll that triggered it, such as "the triggering roll has disadvantage" */
function describeModifier(effect: EffectNode, creature: Creature | null): string {
    const raw = (effect.formula ?? '').trim();
    const negative = raw.startsWith('-');
    const formula = raw === '' ? '?' : describeFormula(negative ? raw.slice(1).trim() : raw, creature);
    const amount = effect.amount ?? 0;

    switch (effect.modifier) {
        case 'ADVANTAGE':
            return 'the triggering roll has advantage';
        case 'DISADVANTAGE':
            return 'the triggering roll has disadvantage';
        case 'ROLL_BONUS':
            return negative ? `${formula} is taken off the triggering roll` : `${formula} is added to the triggering roll`;
        case 'AC_BONUS':
            return `${negative ? '−' : '+'}${formula} AC against the triggering roll`;
        case 'REROLL':
            return 'the triggering roll is made again, and the new roll is used';
        case 'DAMAGE_REDUCTION':
            return `the damage is reduced by ${formula}`;
        case 'DAMAGE_PERCENT':
            return amount >= 100 ? 'the damage is negated' : `the damage is reduced by ${amount}%`;
        case 'RESISTANCE': {
            const element = effect.element ? `${effect.element.toLowerCase()} ` : '';
            return `${amount >= 0 ? '+' : '−'}${Math.abs(amount)} ${element}resistance against the damage`;
        }
        case 'NEGATE':
            return 'what triggered it has no effect';
    }
    return 'changes the triggering roll';
}

/** Describes how long a condition lasts, such as "until the start of its next turn" or "for 3 rounds" */
function describeDuration(effect: EffectNode): string {
    const duration = DURATIONS.find((option) => option.value === effect.duration) ?? DURATIONS[DURATIONS.length - 1];
    if (duration.unit === undefined) return duration.label;

    const amount = effect.duration_amount ?? 1;
    return `for ${amount} ${duration.unit}${amount === 1 ? '' : 's'}`;
}
