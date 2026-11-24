import {Creature} from "./state";
import {create, createNumberInput, createSelect, createTextInput, SelectOption} from "./dom";
import {attachAutofill, describeFormula} from "./variables";

/**
 * How often an action can be used: as often as the creature likes, a number of times per short or long rest, or once
 * until a roll of a die at the start of its turn recharges it
 */

export const LIMIT_NONE = 0;
export const LIMIT_SHORT_REST = 1;
export const LIMIT_LONG_REST = 2;
export const LIMIT_RECHARGE = 3;

const LIMIT_TYPES: SelectOption[] = [
    [LIMIT_NONE, 'Unlimited'],
    [LIMIT_SHORT_REST, 'Per short rest'],
    [LIMIT_LONG_REST, 'Per long rest'],
    [LIMIT_RECHARGE, 'Recharge'],
];

/** The dice that can be rolled to recharge an action */
const RECHARGE_DICE: SelectOption[] = [2, 4, 6, 8, 10, 12, 20, 100].map((sides) => [sides, `d${sides}`]);

/** The type of action that is a legendary action, which spends the creature's legendary actions */
export const LEGENDARY = 4;

/** What an action keeps about how often it can be used */
export interface Usage {
    limit_type: number,
    limit_uses: string | null,
    recharge_min: number | null,
    recharge_max: number | null,
    recharge_die: number | null,
}

/** Copies how often an action can be used, filling in what older actions don't have */
export function copyUsage(usage: Partial<Usage>): Usage {
    return {
        limit_type: usage.limit_type ?? LIMIT_NONE,
        limit_uses: usage.limit_uses ?? null,
        recharge_min: usage.recharge_min ?? null,
        recharge_max: usage.recharge_max ?? null,
        recharge_die: usage.recharge_die ?? null,
    };
}

/**
 * Describes how often an action can be used as it is written behind its name, such as "3/Short Rest" or
 * "Recharge 5–6", or an empty string when it is unlimited
 */
export function describeUsage(usage: Partial<Usage>, creature: Creature | null): string {
    switch (usage.limit_type ?? LIMIT_NONE) {
        case LIMIT_SHORT_REST:
        case LIMIT_LONG_REST: {
            const rest = usage.limit_type === LIMIT_SHORT_REST ? 'Short Rest' : 'Long Rest';
            const uses = (usage.limit_uses ?? '').trim();
            return uses === '' ? '' : `${describeFormula(uses, creature)}/${rest}`;
        }
        case LIMIT_RECHARGE: {
            const {recharge_min: min, recharge_max: max, recharge_die: die} = usage;
            if (!min || !max || !die) return '';
            const range = min === max ? `${min}` : `${min}–${max}`;
            return die === 6 ? `Recharge ${range}` : `Recharge ${range} on a d${die}`;
        }
        default:
            return '';
    }
}

/**
 * Describes how many legendary actions a legendary action spends as a statblock writes it, such as "Costs 2 Actions",
 * or an empty string when it is the usual one or isn't a legendary action
 */
export function describeLegendaryCost(action: {type: number, legendary_cost?: number}): string {
    const cost = action.legendary_cost ?? 1;
    return action.type === LEGENDARY && cost > 1 ? `Costs ${cost} Actions` : '';
}

/** The fields for how often an action can be used, which show what the chosen kind of limit needs */
export function buildUsageEditor(usage: Usage): HTMLElement {
    const type = createSelect(LIMIT_TYPES, usage.limit_type);
    type.title = 'How often the action can be used';

    const fields = create('span', 'action-usage-fields');
    const renderFields = () => {
        if (usage.limit_type === LIMIT_SHORT_REST || usage.limit_type === LIMIT_LONG_REST) {
            fields.replaceChildren(...buildRestFields(usage));
        } else if (usage.limit_type === LIMIT_RECHARGE) {
            fields.replaceChildren(...buildRechargeFields(usage));
        } else {
            fields.replaceChildren();
        }
    };
    type.addEventListener('change', () => {
        usage.limit_type = Number(type.value);
        renderFields();
    });
    renderFields();

    const element = create('div', 'action-usage');
    element.append(create('span', 'text-gray-500', 'Uses'), type, fields);
    return element;
}

/** How many times the action can be used per rest */
function buildRestFields(usage: Usage): HTMLElement[] {
    usage.limit_uses ??= '1';
    const uses = createTextInput(usage.limit_uses, 'Uses, e.g. 3 or PROF', (value) => usage.limit_uses = value);
    uses.classList.add('action-usage-uses');
    attachAutofill(uses, true);
    return [uses, create('span', 'text-gray-500', 'times')];
}

/** The rolls of a die that recharge the action, which start off as the usual 5–6 on a d6 */
function buildRechargeFields(usage: Usage): HTMLElement[] {
    usage.recharge_die ??= 6;
    usage.recharge_max ??= usage.recharge_die;
    usage.recharge_min ??= Math.max(1, usage.recharge_max - 1);

    const min = buildRollInput(usage.recharge_min, (value) => usage.recharge_min = value);
    const max = buildRollInput(usage.recharge_max, (value) => usage.recharge_max = value);
    const die = createSelect(RECHARGE_DICE, usage.recharge_die);
    const limitToDie = () => {
        min.max = max.max = String(usage.recharge_die);
    };
    die.addEventListener('change', () => {
        usage.recharge_die = Number(die.value);
        limitToDie();
    });
    limitToDie();

    return [min, create('span', 'text-gray-500', 'to'), max, create('span', 'text-gray-500', 'on a'), die];
}

function buildRollInput(value: number, onInput: (value: number | null) => void): HTMLInputElement {
    const input = createNumberInput(value, onInput, 1);
    input.classList.add('action-usage-number');
    input.required = true;
    return input;
}
