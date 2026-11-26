/**
 * The statblock of the open creature, which is edited in place. Changes save on their own shortly after they are made,
 * and the creature is always sent whole
 */

import {postOnce} from "../../restaurant/shared";
import {Creature, Dc, getCreature, getTemplate, getTemplatesOfRank, rankClass, setCompendium, state} from "./state";
import {refreshActiveRow, renderSidebar} from "./sidebar";
import {describeResistance, renderFeatures, renderResistances} from "./features";
import {openTemplateModal} from "./templates";
import {create} from "./dom";
import {attachAutofill, resolveFormula} from "./variables";

/** How long after the last change the creature is saved */
const SAVE_DELAY = 700;

/** The open creature as it is being edited, ahead of what has been saved */
let draft: Creature | null = null;

/** Counts the changes made, and which of them have been saved, so a save finishing doesn't undo newer changes */
let editVersion = 0;
let savedVersion = 0;
let saveTimer: number | undefined = undefined;
/** Saves run one after another, so an older save can never finish after a newer one and undo it */
let saveQueue: Promise<void> = Promise.resolve();

type SaveStatus = 'saved' | 'pending' | 'saving' | 'invalid' | 'error';

const STATUS_LABELS: Record<SaveStatus, string> = {
    saved: 'Saved',
    pending: 'Unsaved changes',
    saving: 'Saving...',
    invalid: 'Fix the highlighted fields',
    error: 'Not saved',
};

/** The fields that are text, as opposed to numbers */
const TEXT_FIELDS = ['name', 'base_ac'];
/** The number fields that may be left empty */
const OPTIONAL_FIELDS = ['temp_hp', 'base_swim_speed', 'base_climb_speed', 'base_fly_speed', 'base_burrow_speed'];
/** The fields besides the ability scores that the shown modifiers depend on */
const MODIFIER_FIELDS = ['proficiency_bonus', 'base_ac', 'base_hp'];

function getForm(): HTMLFormElement {
    return document.getElementById('creature-form') as HTMLFormElement;
}

/** Gets the creature as it is being edited, if it is the open one */
export function getDraft(uuid: string | null): Creature | null {
    return draft !== null && draft.uuid === uuid ? draft : null;
}

export function hasUnsavedChanges(): boolean {
    return editVersion !== savedVersion;
}

//| Rendering

/**
 * Shows the open creature. Changes that haven't been saved yet are kept, so a response arriving while typing doesn't
 * overwrite what was typed since
 */
export function renderSheet(): void {
    const creature = getCreature(state.selected);
    getForm().classList.toggle('hidden', creature === null);
    document.getElementById('creature-empty')!.classList.toggle('hidden', creature !== null);

    if (creature === null) {
        draft = null;
        return;
    }

    const opened = getDraft(creature.uuid) === null;
    if (opened || !hasUnsavedChanges()) {
        draft = structuredClone(creature);
        fillForm(draft, opened);
    }

    renderGranted();
}

/**
 * Fills in the fields of the statblock
 * @param opened Whether the creature was only just opened, as otherwise the field being typed in is left alone
 */
function fillForm(creature: Creature, opened: boolean): void {
    const form = getForm();
    for (const element of Array.from(form.elements)) {
        const input = element as HTMLInputElement | HTMLSelectElement;
        if (input.name === '' || !(input.name in creature)) continue;
        if (!opened && input === document.activeElement) continue;

        const value = creature[input.name as keyof Creature];
        input.value = value === null ? '' : String(value);
    }

    refreshModifiers();
}

function formatBonus(bonus: number): string {
    return `${bonus >= 0 ? '+' : '−'}${Math.abs(bonus)}`;
}

/** The modifier of an ability score field such as base_strength, such as +2 for 14 */
function abilityModifier(creature: Creature, ability: string): number {
    return Math.floor(((creature[ability as keyof Creature] as number) - 10) / 2);
}

/** Shows the modifier of each ability score, the saving throw bonus that comes with it, and what the AC comes to */
function refreshModifiers(): void {
    if (draft === null) return;
    const creature = draft;

    document.querySelectorAll<HTMLElement>('[data-modifier]').forEach((element) => {
        element.textContent = `(${formatBonus(abilityModifier(creature, element.dataset.modifier!))})`;
    });

    // Half proficiency rounds down, as it does in the rules
    document.querySelectorAll<HTMLElement>('[data-save]').forEach((element) => {
        const ability = element.dataset.save!;
        const level = creature[`save_${ability.slice('base_'.length)}` as keyof Creature] as number;
        const proficiency = Math.floor(level * creature.proficiency_bonus);
        element.textContent = formatBonus(abilityModifier(creature, ability) + proficiency);
    });

    // The armor class is a formula, so what it comes to is shown beside it
    const ac = document.querySelector<HTMLElement>('[data-ac]');
    if (ac !== null) {
        const value = resolveFormula('base_ac', creature);
        ac.textContent = value === null ? '(?)' : `(${value})`;
        ac.title = value === null ? "The formula can't be worked out" : '';
    }
}

/** Renders the creature templates and traits of the open creature, and everything they grant */
function renderGranted(): void {
    if (draft === null) return;

    renderTemplateChips(draft);
    renderResistances(document.getElementById('creature-resistances')!, draft);
    renderFeatures(document.getElementById('creature-features')!, draft);
}

/** Shows the creature's templates as chips that open the template modal, as they are chosen and edited there */
function renderTemplateChips(creature: Creature): void {
    const container = document.getElementById('template-chips')!;
    container.replaceChildren();

    // Types come first, the major type ahead of the minor ones, followed by the templates that are no type
    const templates = [
        ...getTemplatesOfRank(creature, 'major'),
        ...getTemplatesOfRank(creature, 'minor'),
        ...getTemplatesOfRank(creature, null),
    ];
    for (const template of templates) {
        const rank = template.type_rank;
        const chip = create('button', `statblock-chip statblock-chip-link ${rankClass(rank)}`, template.name);
        chip.type = 'button';
        const kind = rank === null ? 'Template' : `${rank[0].toUpperCase()}${rank.slice(1)} type`;
        chip.title = `${kind}: ${template.resistances.map(describeResistance).join(', ') || 'no resistances'}`;
        chip.addEventListener('click', () => openTemplateModal(template.code));
        container.appendChild(chip);
    }

    const add = create('button', 'statblock-chip statblock-chip-add', creature.templates.length === 0 ? '+ type' : '+');
    add.type = 'button';
    add.title = 'Choose creature templates';
    add.dataset.dusk = 'template-open';
    add.addEventListener('click', () => openTemplateModal(null));
    container.appendChild(add);
}

/** Gets the uuids of the traits of the open creature as they are being edited, or null when none is open */
export function getOpenTraits(): string[] | null {
    return draft?.traits ?? null;
}

/** Adds a trait to the open creature, or removes it when it has it already */
export function toggleTrait(uuid: string): void {
    if (draft === null) return;

    draft.traits = draft.traits.includes(uuid) ? draft.traits.filter((other) => other !== uuid) : [...draft.traits, uuid];
    markChanged();
    renderGranted();
    refreshActiveRow();
}

/** Gives a set variable of one of the open creature's traits a value */
export function setTraitValue(uuid: string, code: string, value: string): void {
    if (draft === null) return;

    draft.trait_values = {...draft.trait_values, [uuid]: {...draft.trait_values[uuid], [code]: value}};
    markChanged();
    renderGranted();
}

/** Gets the codes of the templates of the open creature as they are being edited, or null when none is open */
export function getOpenTemplates(): string[] | null {
    return draft?.templates ?? null;
}

/** Adds a creature template to the open creature, or removes it when it has it already */
export function toggleTemplate(code: string): void {
    if (draft === null) return;

    if (draft.templates.includes(code)) {
        draft.templates = draft.templates.filter((other) => other !== code);
    } else {
        // A creature has one major type, so a new one takes the place of the one it had
        const replaced = getTemplate(code)?.type_rank === 'major'
            ? getTemplatesOfRank(draft, 'major').map((template) => template.code)
            : [];
        draft.templates = [...draft.templates.filter((other) => !replaced.includes(other)), code];
    }
    markChanged();
    renderGranted();
    refreshActiveRow();
}

/** Gives the open creature new DCs, which saves it straight away */
export function setDcs(dcs: Dc[]): void {
    if (draft === null) return;

    draft.dcs = dcs;
    markChanged();
    renderGranted();
    flushSave();
}

//| Editing

export function setupSheet(): void {
    const form = getForm();
    attachAutofill(form.elements.namedItem('base_ac') as HTMLInputElement, true);

    form.addEventListener('input', (event) => {
        const input = event.target as HTMLInputElement | HTMLSelectElement;
        if (draft === null || input.name === '') return;

        (draft as any)[input.name] = parseField(input);
        markChanged();

        if (input.closest('.statblock-abilities') !== null || MODIFIER_FIELDS.includes(input.name)) {
            refreshModifiers();
        }
        refreshActiveRow();

        // Traits fill in variables, which take their values from the fields
        renderFeatures(document.getElementById('creature-features')!, draft);
    });

    // Leaving a field saves straight away rather than waiting
    form.addEventListener('focusout', () => flushSave());

    document.addEventListener('keydown', (event) => {
        if ((event.ctrlKey || event.metaKey) && event.key === 's') {
            event.preventDefault();
            flushSave();
        }
    });

    window.addEventListener('beforeunload', (event) => {
        if (hasUnsavedChanges()) event.preventDefault();
    });
}

function parseField(input: HTMLInputElement | HTMLSelectElement): string | number | null {
    if (TEXT_FIELDS.includes(input.name)) {
        return input.value;
    }
    if (input.value === '') {
        return OPTIONAL_FIELDS.includes(input.name) ? null : 0;
    }
    return Number(input.value);
}

function markChanged(): void {
    editVersion++;
    setStatus('pending');
    window.clearTimeout(saveTimer);
    saveTimer = window.setTimeout(save, SAVE_DELAY);
}

function setStatus(status: SaveStatus): void {
    const element = document.getElementById('save-status')!;
    element.dataset.status = status;
    element.textContent = STATUS_LABELS[status];
}

/** Saves the open creature now if it has changes waiting to be saved, and waits for any save still running */
export async function flushSave(): Promise<void> {
    if (saveTimer !== undefined) save();
    await saveQueue;
}

/** Drops changes waiting to be saved, for when the creature is about to be deleted */
export function cancelSave(): void {
    window.clearTimeout(saveTimer);
    saveTimer = undefined;
    savedVersion = editVersion;
}

function save(): Promise<void> {
    window.clearTimeout(saveTimer);
    saveTimer = undefined;
    saveQueue = saveQueue.then(saveDraft);
    return saveQueue;
}

async function saveDraft(): Promise<void> {
    // Earlier saves in the queue may have saved everything already, or another creature may have been opened since
    if (draft === null || !hasUnsavedChanges()) return;

    // Invalid fields are highlighted rather than reported, as reporting would take the focus while typing
    if (!getForm().checkValidity()) {
        setStatus('invalid');
        return;
    }

    const version = editVersion;
    const creature = draft;
    setStatus('saving');

    let response;
    try {
        response = await postOnce(`${state.apiUrl}/creature/${creature.uuid}/edit`, JSON.stringify(creature));
    } catch {
        // The error has already been shown to the user
        setStatus('error');
        return;
    }
    if (response !== undefined && !response.ok) {
        setStatus('error');
        return;
    }

    // Only counts as saved when nothing was changed while saving, otherwise the newer changes are saved next
    if (editVersion === version && draft?.uuid === creature.uuid) {
        savedVersion = version;
        setStatus('saved');
    }

    // Undefined when the very same save was only just sent, which has then saved this already
    if (response !== undefined) {
        setCompendium(response.data.compendium);
    }
}

//| Selecting

/** Opens a creature, saving the one that was open first */
export async function selectCreature(uuid: string | null): Promise<void> {
    if (uuid === state.selected) return;
    await flushSave();

    state.selected = uuid;
    draft = null;
    editVersion = savedVersion = 0;
    setStatus('saved');

    const url = new URL(window.location.href);
    if (uuid === null) {
        url.searchParams.delete('creature');
    } else {
        url.searchParams.set('creature', uuid);
    }
    history.replaceState(null, '', url);

    renderSidebar();
    renderSheet();
    document.querySelector(`#creature-list [data-uuid="${uuid}"]`)?.scrollIntoView({block: 'nearest'});
}
