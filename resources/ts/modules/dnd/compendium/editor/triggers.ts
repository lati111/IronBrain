import {ReactionTrigger, state} from "./state";
import {create, createNumberInput, createSelect, createTextInput} from "./dom";

/**
 * What triggers a reaction: an event that happens to the creature itself, an ally or an enemy within range, and when
 * during the roll the reaction happens. Kept as data so the reactions that can be used can later be offered when such
 * an event happens. Anything else is written out as a custom condition, which is triggered by hand
 */

const CUSTOM = 'CUSTOM';

const TARGETS: Record<string, {label: string, subject: string}> = {
    SELF: {label: 'Itself', subject: 'this creature'},
    ALLY: {label: 'An ally', subject: 'an ally'},
    ENEMY: {label: 'An enemy', subject: 'an enemy'},
};

const TIMINGS: Record<string, {label: string, text: string}> = {
    BEFORE_ROLL: {label: 'Before the roll', text: 'before the roll'},
    AFTER_ROLL: {label: 'After the roll', text: 'after the roll'},
    AFTER_RESULT: {label: 'After the result', text: 'after the result'},
};

/** Examples of what the tag of an event can be, shown while it is empty */
const TAG_EXAMPLES: Record<string, string> = {
    ATTACKED: 'Any attack, or e.g. melee',
    HIT: 'Any attack, or e.g. melee',
    MISSED: 'Any attack, or e.g. ranged',
    SAVE_SUCCEEDED: 'Any save, or e.g. DEX',
    SAVE_FAILED: 'Any save, or e.g. WIS',
    ROLL: 'Any roll, or e.g. athletics',
    SPELL_CAST: 'Any spell, or e.g. fireball',
};

/** Counts the trigger editors made, to give the radio buttons of each a name of their own */
let editors = 0;

/** The trigger a new reaction starts with */
export function newTrigger(): ReactionTrigger {
    return {event: 'HIT', tag: null, target: 'SELF', range_ft: null, timing: 'AFTER_ROLL', custom: null};
}

/** Formats a code such as "SLEIGHT_OF_HAND" as "sleight of hand" */
function lowerCode(code: string): string {
    return code.replace(/_/g, ' ').toLowerCase();
}

/**
 * Describes what triggers a reaction, such as "Trigger: when an ally within 30 ft. is hit by an attack (melee), after
 * the roll."
 */
export function describeTrigger(trigger: ReactionTrigger): string {
    if (trigger.event === CUSTOM) return `Trigger: ${trigger.custom ?? ''} (triggered by hand).`;

    const event = state.reactionTriggers.events[trigger.event];
    let text = `Trigger: when ${TARGETS[trigger.target]?.subject ?? 'a creature'}`;
    if (trigger.target !== 'SELF' && trigger.range_ft !== null) text += ` within ${trigger.range_ft} ft.`;
    text += ` ${event?.label ?? lowerCode(trigger.event)}`;
    if (trigger.tag) text += ` (${event?.tag === 'text' ? trigger.tag : lowerCode(trigger.tag)})`;
    if (event?.timed && trigger.timing !== null) text += `, ${TIMINGS[trigger.timing]?.text ?? lowerCode(trigger.timing)}`;
    return `${text}.`;
}

/** The editor of what triggers a reaction, which changes the trigger as it is edited */
export function buildTriggerEditor(trigger: ReactionTrigger): HTMLElement {
    const element = create('div', 'reaction-trigger');
    element.dataset.dusk = 'reaction-trigger';
    const radioName = `reaction-trigger-${++editors}`;

    const render = () => {
        const eventRow = buildEventRow(trigger, () => {
            render();
            element.querySelector<HTMLElement>('[data-focus]')?.focus();
        });
        // A custom trigger is only described, so it has no target or timing
        if (trigger.event === CUSTOM) {
            element.replaceChildren(eventRow);
        } else {
            element.replaceChildren(eventRow, buildTargetRow(trigger, radioName, render));
        }
    };
    render();

    return element;
}

/** A labelled field of the trigger editor */
function field(label: string, input: HTMLElement): HTMLLabelElement {
    const element = create('label', 'reaction-trigger-field');
    element.append(create('span', 'text-gray-500 text-sm', label), input);
    return element;
}

/** The row of what happens: the event, and the tag or custom condition it needs */
function buildEventRow(trigger: ReactionTrigger, onEventChange: () => void): HTMLElement {
    const events = state.reactionTriggers.events;
    const options = Object.entries(events).map(([code, event]): [string, string] =>
        [code, event.label.charAt(0).toUpperCase() + event.label.slice(1)]);
    const eventSelect = createSelect(options, trigger.event);
    eventSelect.dataset.dusk = 'reaction-trigger-event';
    eventSelect.addEventListener('change', () => {
        const before = events[trigger.event];
        trigger.event = eventSelect.value;
        const after = events[trigger.event];
        // A tag of another kind means something else, so it doesn't carry over
        if (before?.tag !== after?.tag) trigger.tag = null;
        if (after?.timed && trigger.timing === null) trigger.timing = 'AFTER_ROLL';
        onEventChange();
    });

    const row = create('div', 'reaction-trigger-row');
    row.append(field('Trigger', eventSelect));

    if (trigger.event === CUSTOM) {
        const custom = createTextInput(trigger.custom ?? '', 'e.g. a creature it can see casts a spell',
            (value) => trigger.custom = value);
        custom.dataset.focus = '';
        custom.dataset.dusk = 'reaction-trigger-custom';
        custom.title = "What triggers the reaction, which isn't picked up on its own and is used by hand";
        row.append(field('When', custom));
        return row;
    }

    const event = events[trigger.event];
    if (event?.tag === 'text') {
        const tag = createTextInput(trigger.tag ?? '', TAG_EXAMPLES[trigger.event] ?? 'Any',
            (value) => trigger.tag = value.trim() === '' ? null : value, 64);
        // Left empty, it triggers on anything
        tag.required = false;
        tag.dataset.dusk = 'reaction-trigger-tag';
        tag.title = 'Only trigger on what has this tag, or on anything when left empty';
        row.append(field('Tag', tag));
    } else if (event?.tag === 'element' || event?.tag === 'condition') {
        const [codes, anyLabel] = event.tag === 'element'
            ? [state.elements, 'any type']
            : [state.conditions, 'any condition'];
        row.append(field('Of', buildAnyCodeSelect(codes, trigger.tag, anyLabel, (value) => trigger.tag = value)));
    }
    return row;
}

/** The row of who it happens to, within what range, and when during the roll the reaction comes */
function buildTargetRow(trigger: ReactionTrigger, radioName: string, onTargetChange: () => void): HTMLElement {
    const row = create('div', 'reaction-trigger-row');
    row.append(field('Happens to', buildTargetRadios(trigger, radioName, onTargetChange)));

    // What happens to the creature itself is always in range
    if (trigger.target !== 'SELF') {
        const range = createNumberInput(trigger.range_ft,
            (value) => trigger.range_ft = value === null ? null : Math.max(0, Math.round(value)), 0, 10000);
        range.classList.add('reaction-trigger-range');
        range.step = '5';
        range.placeholder = 'Any';
        range.dataset.dusk = 'reaction-trigger-range';
        range.title = 'How far away it can happen, in feet, or any distance when left empty';
        const within = field('Within', range);
        within.append(create('span', 'text-gray-500 text-sm', 'ft.'));
        row.append(within);
    }

    if (state.reactionTriggers.events[trigger.event]?.timed) {
        const options = state.reactionTriggers.timings.map((code): [string, string] =>
            [code, TIMINGS[code]?.label ?? lowerCode(code)]);
        const timing = createSelect(options, trigger.timing ?? 'AFTER_ROLL');
        timing.dataset.dusk = 'reaction-trigger-timing';
        timing.title = 'Whether the reaction comes before the roll, once the roll is known, or once what it leads to is decided';
        timing.addEventListener('change', () => trigger.timing = timing.value);
        row.append(field('When', timing));
    }
    return row;
}

function buildTargetRadios(trigger: ReactionTrigger, radioName: string, onChange: () => void): HTMLElement {
    const targets = create('div', 'reaction-trigger-targets');
    for (const [code, target] of Object.entries(TARGETS)) {
        const radio = create('input');
        radio.type = 'radio';
        radio.name = radioName;
        radio.value = code;
        radio.checked = trigger.target === code;
        radio.dataset.dusk = `reaction-trigger-target-${code.toLowerCase()}`;
        radio.addEventListener('change', () => {
            trigger.target = code;
            onChange();
        });

        const option = create('label', 'reaction-trigger-target');
        option.append(radio, create('span', '', target.label));
        targets.appendChild(option);
    }
    return targets;
}

/** A select of codes, with a first option that stands for any of them */
function buildAnyCodeSelect(codes: string[], value: string | null, anyLabel: string,
                            onChange: (value: string | null) => void): HTMLSelectElement {
    const select = createSelect([['', anyLabel], ...codes.map((code): [string, string] => [code, lowerCode(code)])], value);
    select.addEventListener('change', () => onChange(select.value === '' ? null : select.value));
    return select;
}
