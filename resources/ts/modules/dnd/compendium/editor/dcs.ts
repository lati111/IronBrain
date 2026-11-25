/**
 * The DCs of a creature, such as the DC of its wizard spells. They are edited in a modal of their own, opened next to
 * its proficiency bonus. Formulas use a DC as a variable by its code, which takes the value of its formula
 */

import {closeModal, openModal} from "../../../../components/modal";
import {Dc, state} from "./state";
import {getDraft, setDcs} from "./sheet";
import {attachAutofill, evaluate} from "./variables";
import {create, createRemoveButton} from "./dom";

/** The pattern codes follow, kept in line with the server: capitals, digits and underscores, starting with a capital */
const CODE_PATTERN = /^[A-Z][A-Z0-9_]*$/;
const CODE_LENGTH = 32;
const MAX_DCS = 50;

/** A DC as it is edited, which remembers whether its code was typed or is still made from its name */
interface DcDraft extends Dc {
    typedCode: boolean,
}

/** The DCs being edited in the modal, which only become the creature's once they are saved */
let editing: DcDraft[] = [];
/** Shows again what each DC being edited comes to */
let valueRefreshers: (() => void)[] = [];

/** Makes a code from the name of a DC, so "Spell save (wizard)" becomes SPELL_SAVE_WIZARD */
export function codeFromName(name: string): string {
    const code = name.toUpperCase().replace(/[^A-Z0-9]+/g, '_').replace(/^_+|_+$/g, '');
    if (code === '') return '';
    return (/^[A-Z]/.test(code) ? code : `DC_${code}`).slice(0, CODE_LENGTH).replace(/_+$/, '');
}

//| Modal

/** Opens the DCs of the open creature to edit them */
export function openDcModal(): void {
    const creature = getDraft(state.selected);
    if (creature === null) return;

    editing = creature.dcs.map((dc) => ({...dc, typedCode: dc.code !== codeFromName(dc.name)}));
    renderDcModal();
    openModal('dc-modal');
    document.querySelector<HTMLInputElement>('#dc-list input')?.focus();
}

function renderDcModal(): void {
    const list = document.getElementById('dc-list')!;
    list.replaceChildren();
    valueRefreshers = [];

    if (editing.length === 0) {
        list.appendChild(create('p', 'text-gray-400 text-sm',
            'No DCs yet. Add one for each kind of DC the creature forces, such as its spell save DC.'));
    }
    editing.forEach((dc) => list.appendChild(buildRow(dc)));

    (document.getElementById('dc-add') as HTMLButtonElement).disabled = editing.length >= MAX_DCS;
    document.getElementById('dc-error')!.textContent = '';
}

/** Builds the fields of a DC: its name, the code it is used by, its formula and what that comes to */
function buildRow(dc: DcDraft): HTMLElement {
    const row = create('div', 'dc-row');
    row.dataset.dusk = 'dc-row';

    const name = createField('dc-name', dc.name, 64, 'Spell save (wizard)', 'What the DC is for');
    const code = createField('dc-code', dc.code, CODE_LENGTH, 'SPELL_SAVE_WIZARD', 'The variable formulas use the DC by');
    const formula = createField('dc-formula', dc.formula, 255, '8+PROF+INT', 'What the DC comes to');
    attachAutofill(formula, true);

    const value = create('span', 'dc-value');
    const refreshValue = () => {
        const creature = getDraft(state.selected);
        const total = creature === null || dc.formula.trim() === ''
            ? null
            : evaluate(dc.formula, {...creature, dcs: editing});
        value.textContent = total === null ? '' : `= ${Math.floor(total)}`;
    };

    // The code follows the name until it is typed itself
    name.addEventListener('input', () => {
        dc.name = name.value;
        if (!dc.typedCode) {
            dc.code = code.value = codeFromName(name.value);
            refreshValues();
        }
    });
    code.addEventListener('input', () => {
        const caret = code.selectionStart;
        code.value = code.value.toUpperCase().replace(/[^A-Z0-9_]/g, '_');
        code.setSelectionRange(caret, caret);
        dc.code = code.value;
        dc.typedCode = code.value !== '';
        refreshValues();
    });
    formula.addEventListener('input', () => {
        dc.formula = formula.value;
        refreshValues();
    });

    const remove = createRemoveButton(() => {
        editing.splice(editing.indexOf(dc), 1);
        renderDcModal();
    });
    remove.setAttribute('aria-label', 'Remove');

    valueRefreshers.push(refreshValue);
    refreshValue();
    row.append(name, code, formula, value, remove);
    return row;
}

/** Creates a text field of a DC row, whose class doubles as its dusk name */
function createField(
    className: string,
    value: string,
    maxLength: number,
    placeholder: string,
    title: string,
): HTMLInputElement {
    const input = create('input', `underlined ${className}`);
    input.type = 'text';
    input.maxLength = maxLength;
    input.placeholder = placeholder;
    input.title = title;
    input.value = value;
    input.dataset.dusk = className;
    return input;
}

/** DCs can use each other, so a change to one can change what the others come to */
function refreshValues(): void {
    valueRefreshers.forEach((refresh) => refresh());
}

export function addDc(): void {
    if (editing.length >= MAX_DCS) return;
    editing.push({name: '', code: '', formula: '8+PROF+', typedCode: false});
    renderDcModal();
    document.querySelector<HTMLInputElement>('#dc-list .dc-row:last-child .dc-name')?.focus();
}

/** Checks the DCs being edited, returning what is wrong with them or null when nothing is */
function validate(): string | null {
    const builtIn = new Set(state.variables.flatMap((variable) => variable.names));
    const seen = new Set<string>();

    for (const dc of editing) {
        const label = dc.name.trim() || 'A DC';
        if (dc.name.trim() === '') return 'Every DC needs a name';
        if (dc.formula.trim() === '') return `${label} needs a formula`;
        if (!CODE_PATTERN.test(dc.code)) {
            return `The code of ${label} must start with a letter, and only have letters, digits and underscores`;
        }
        if (builtIn.has(dc.code)) return `${dc.code} is already a variable, so ${label} needs another code`;
        if (seen.has(dc.code)) return `Two DCs share the code ${dc.code}`;
        seen.add(dc.code);
    }
    return null;
}

/** Makes the DCs being edited the creature's, which saves it */
export function saveDcs(): void {
    const error = validate();
    document.getElementById('dc-error')!.textContent = error ?? '';
    if (error !== null) return;

    setDcs(editing.map(({name, code, formula}) => ({name: name.trim(), code, formula: formula.trim()})));
    closeModal('dc-modal');
}
