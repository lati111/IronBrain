/**
 * The creature template modal: a searchable list of templates with a preview of what the selected one does, which can
 * also be edited in place, or swapped for a new template
 */

import {openModal} from "../../../../components/modal";
import {CreatureTemplate, getTemplate, newResistance, postCompendium, rankClass, Resistance, state, TypeRank} from "./state";
import {getOpenTemplates, toggleTemplate} from "./sheet";
import {describeCap, describeResistance} from "./features";
import {create, createRemoveButton, createSelect, createTextInput} from "./dom";

const MODAL_ID = 'template-modal';

/** A template being edited, or made when it has no code yet */
interface TemplateDraft {
    code: string | null,
    name: string,
    type_rank: TypeRank | null,
    resistances: Resistance[],
}

const RANK_LABELS: Record<string, string> = {
    major: 'Major',
    minor: 'Minor',
    none: 'Template',
};

const RANK_ORDER = ['major', 'minor', 'none'];

/** The code of the template that is previewed */
let selected: string | null = null;
let editing: TemplateDraft | null = null;

function isOpen(): boolean {
    return !document.getElementById(MODAL_ID)!.classList.contains('hidden');
}

function getSearch(): HTMLInputElement {
    return document.getElementById('template-search') as HTMLInputElement;
}

/** Opens the modal, previewing the given template if there is one */
export function openTemplateModal(code: string | null = null): void {
    selected = code;
    editing = null;
    getSearch().value = '';
    // Opened first, as rendering is skipped while the modal is closed
    openModal(MODAL_ID);
    renderTemplateModal();
    getSearch().focus();
}

/** Shows the templates and the selected one. A template being edited is left alone, so updates don't undo typing */
export function renderTemplateModal(): void {
    if (!isOpen()) return;

    renderTemplateList();
    if (editing === null) renderDetail();
}

//| List

/** Lists the templates the open creature has first, then by rank and name */
function compareTemplates(a: CreatureTemplate, b: CreatureTemplate, open: string[] | null): number {
    const hasA = open?.includes(a.code) ?? false;
    const hasB = open?.includes(b.code) ?? false;
    return Number(hasB) - Number(hasA)
        || RANK_ORDER.indexOf(a.type_rank ?? 'none') - RANK_ORDER.indexOf(b.type_rank ?? 'none')
        || a.name.localeCompare(b.name);
}

export function renderTemplateList(): void {
    const search = getSearch().value.trim().toLowerCase();
    const open = getOpenTemplates();
    const matches = state.compendium.templates
        .filter((template) => template.name.toLowerCase().includes(search))
        .sort((a, b) => compareTemplates(a, b, open));
    const list = document.getElementById('template-list')!;

    list.replaceChildren(...matches.map((template) => {
        const row = create('li', `template-row ${rankClass(template.type_rank)}`);
        row.dataset.code = template.code;
        row.classList.toggle('active', template.code === selected);
        row.tabIndex = 0;

        if (open !== null) {
            const checkbox = create('input', 'template-assign');
            checkbox.type = 'checkbox';
            checkbox.checked = open.includes(template.code);
            checkbox.title = checkbox.checked ? 'Remove from this creature' : 'Add to this creature';
            checkbox.addEventListener('click', (event) => event.stopPropagation());
            checkbox.addEventListener('change', () => {
                toggleTemplate(template.code);
                renderTemplateModal();
            });
            row.appendChild(checkbox);
        }

        row.appendChild(create('span', 'truncate flex-1', template.name));
        row.appendChild(create('span', 'rank-badge', RANK_LABELS[template.type_rank ?? 'none']));
        row.addEventListener('click', () => select(template.code));
        row.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' && event.target === row) select(template.code);
        });
        return row;
    }));

    if (matches.length === 0) {
        const empty = state.compendium.templates.length === 0 ? 'No templates yet' : 'No templates match';
        list.appendChild(create('li', 'template-none', empty));
    }
}

/** Asks before leaving a template that is being edited */
function leaveEdit(): boolean {
    return editing === null || window.confirm('Discard your changes to this template?');
}

function select(code: string): void {
    if (code === selected && editing === null) return;
    if (!leaveEdit()) return;

    selected = code;
    editing = null;
    renderTemplateList();
    renderDetail();
}

export function setupTemplateModal(): void {
    getSearch().addEventListener('keydown', (event) => {
        if (event.key !== 'Enter') return;

        event.preventDefault();
        const first = document.querySelector<HTMLElement>('#template-list .template-row');
        if (first !== null) select(first.dataset.code!);
    });
}

//| Detail

function renderDetail(): void {
    const detail = document.getElementById('template-detail')!;
    const template = selected === null ? null : getTemplate(selected);

    if (editing !== null) {
        detail.replaceChildren(buildEditor(editing));
        return;
    }

    if (template === null) {
        selected = null;
        detail.replaceChildren(create('p', 'template-none', 'Pick a template to see what it does, or make a new one.'));
        return;
    }

    const edit = create('button', 'interactive px-4 py-1 ml-auto', 'Edit');
    edit.type = 'button';
    edit.addEventListener('click', () => startEdit({
        code: template.code,
        name: template.name,
        type_rank: template.type_rank,
        resistances: template.resistances.map((resistance) => ({...resistance})),
    }));
    const header = create('div', 'flex items-center gap-2');
    header.append(create('h3', 'text-xl font-semibold truncate', template.name), edit);

    const users = state.compendium.creatures.filter((other) => other.templates.includes(template.code)).length;
    const children: HTMLElement[] = [
        header,
        create('span', `rank-badge self-start ${rankClass(template.type_rank)}`, RANK_LABELS[template.type_rank ?? 'none']),
        create('p', 'text-sm text-gray-500', `Used by ${users} ${users === 1 ? 'creature' : 'creatures'}`),
        create('h4', 'template-heading', 'Resistances'),
    ];

    if (template.resistances.length === 0) {
        children.push(create('p', 'text-gray-400', 'This template does not change any resistances.'));
    } else {
        const list = create('ul', 'template-effects');
        for (const resistance of template.resistances) {
            list.appendChild(create('li', '', describeEffect(resistance)));
        }
        children.push(list);
    }

    detail.replaceChildren(...children);
}

/** Describes a resistance modifier as a sentence, such as "Fire +1 (up to medium)" */
export function describeEffect(resistance: Resistance): string {
    const text = describeResistance(resistance);
    return text.charAt(0).toUpperCase() + text.slice(1);
}

//| Editing

export function startNewTemplate(): void {
    if (!leaveEdit()) return;
    selected = null;
    startEdit({code: null, name: '', type_rank: null, resistances: []});
    renderTemplateList();
    document.querySelector<HTMLInputElement>('#template-detail input[name="name"]')?.focus();
}

function startEdit(draft: TemplateDraft): void {
    editing = draft;
    renderDetail();
}

function buildEditor(draft: TemplateDraft): HTMLElement {
    const form = create('form', 'flex flex-col gap-3 flex-1');
    form.autocomplete = 'off';
    form.addEventListener('submit', (event) => {
        event.preventDefault();
        void saveTemplate();
    });

    form.appendChild(create('h3', 'text-xl font-semibold', draft.code === null ? 'New template' : 'Edit template'));

    const name = createTextInput(draft.name, 'Template name...', (value) => draft.name = value, 64);
    name.name = 'name';
    form.appendChild(name);

    // A template is a major type, a minor type, or neither, so ticking one clears the other
    const ranks = create('div', 'flex gap-4');
    const boxes = (['major', 'minor'] as TypeRank[]).map((rank) => {
        const label = create('label', 'flex items-center gap-1');
        const box = create('input');
        box.type = 'checkbox';
        box.name = `type_${rank}`;
        box.checked = draft.type_rank === rank;
        box.addEventListener('change', () => {
            draft.type_rank = box.checked ? rank : null;
            boxes.forEach((other) => other.checked = other.name === `type_${draft.type_rank}`);
        });
        label.append(box, RANK_LABELS[rank]);
        ranks.appendChild(label);
        return box;
    });
    form.appendChild(ranks);

    form.appendChild(create('h4', 'template-heading', 'Resistances'));
    form.appendChild(create('p', 'text-xs text-gray-500',
        'A stage shifts the creature\'s resistance to an element, but an increase can\'t raise it above its cap and a reduction '
        + 'can\'t lower it below. "Damage reduction" instead takes the amount off the damage taken, after resistance.'));

    const rows = create('div', 'flex flex-col gap-2');
    for (const resistance of draft.resistances) {
        rows.appendChild(buildResistanceRow(resistance, () => {
            draft.resistances.splice(draft.resistances.indexOf(resistance), 1);
            renderDetail();
        }));
    }
    form.appendChild(rows);

    const add = create('button', 'interactive px-3 py-1 self-start', '+ Resistance');
    add.type = 'button';
    add.addEventListener('click', () => {
        draft.resistances.push(newResistance(state.elements[0]));
        renderDetail();
    });
    form.appendChild(add);

    const buttons = create('div', 'flex gap-2 mt-auto pt-4');
    const cancel = create('button', 'cancel_interactive px-4 py-2', 'Cancel');
    cancel.type = 'button';
    cancel.addEventListener('click', () => {
        if (!leaveEdit()) return;
        editing = null;
        renderTemplateModal();
    });
    const save = create('button', 'interactive px-4 py-2', 'Save');
    save.type = 'submit';
    save.dataset.dusk = 'template-save';
    buttons.append(save, cancel);
    form.appendChild(buttons);

    return form;
}

/** Builds the fields of a resistance modifier, with a button to remove it */
export function buildResistanceRow(resistance: Resistance, remove: () => void): HTMLElement {
    const row = create('div', 'template-resistance');

    const element = createSelect(
        state.elements.map((code) => [code, code.charAt(0) + code.slice(1).toLowerCase()]),
        resistance.element,
    );
    element.addEventListener('change', () => resistance.element = element.value);

    const stage = create('input');
    stage.type = 'number';
    stage.min = '-10';
    stage.max = '10';
    stage.required = true;
    stage.title = 'Stage';
    stage.value = String(resistance.stage);

    const cap = create('select', 'resistance-cap');
    cap.title = 'Cap: an increase can\'t raise the resistance above this grade, and a reduction can\'t lower it below';
    // Labelled by the way the stage goes, so they are filled in again when it changes direction
    const fillCap = () => {
        cap.replaceChildren();
        for (let grade = 3; grade >= -3; grade--) {
            const option = create('option', '', describeCap(grade, resistance.stage));
            option.value = String(grade);
            cap.appendChild(option);
        }
        cap.value = String(resistance.cap);
    };
    fillCap();
    cap.addEventListener('change', () => resistance.cap = Number(cap.value));

    stage.addEventListener('input', () => {
        const wasReduction = resistance.stage < 0;
        resistance.stage = stage.value === '' ? 0 : Number(stage.value);

        // A cap at the far end of the other way would leave the modifier doing nothing, so it follows the stage
        if (resistance.stage < 0 && resistance.cap === 3) resistance.cap = -3;
        if (resistance.stage > 0 && resistance.cap === -3) resistance.cap = 3;
        if (wasReduction !== resistance.stage < 0) {
            fillCap();
        } else {
            cap.value = String(resistance.cap);
        }
    });

    const reduction = create('label', 'flex items-center gap-1 text-sm whitespace-nowrap');
    reduction.title = 'Takes the amount off the damage taken, after resistance, rather than changing the resistance';
    const reductionBox = create('input');
    reductionBox.type = 'checkbox';
    reductionBox.checked = resistance.is_reduction;
    reduction.append(reductionBox, 'Damage reduction');

    // Damage reduction is a flat amount, so the cap means nothing to it
    const refresh = () => {
        cap.classList.toggle('hidden', resistance.is_reduction);
        stage.title = resistance.is_reduction ? 'Damage taken off' : 'Stage';
    };
    reductionBox.addEventListener('change', () => {
        resistance.is_reduction = reductionBox.checked;
        refresh();
    });
    refresh();

    row.append(element, stage, cap, reduction, createRemoveButton(remove));
    return row;
}

async function saveTemplate(): Promise<void> {
    if (editing === null) return;

    const draft = editing;
    const name = draft.name.trim();
    if (name === '') return;

    const url = draft.code === null ? `${state.apiUrl}/template/create` : `${state.apiUrl}/template/${draft.code}/edit`;
    const body = JSON.stringify({name, type_rank: draft.type_rank, resistances: draft.resistances});
    const data = await postCompendium(url, body);
    if (data === null) return;

    // A new template is made for the creature that is open, so it gets it straight away
    if (draft.code === null && !(getOpenTemplates() ?? [data.code]).includes(data.code)) toggleTemplate(data.code);

    editing = null;
    selected = data.code;
    renderTemplateModal();
}
