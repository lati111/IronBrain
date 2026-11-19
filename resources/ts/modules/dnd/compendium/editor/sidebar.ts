import {setField} from "../../restaurant/shared";
import {cloneTemplate} from "../../restaurant/dom";
import {Creature, describeType, getTemplate, state, TypeRank} from "./state";
import {getDraft, selectCreature} from "./sheet";
import {openDeleteModal} from "./delete";

/** The sidebar lists and searches the creatures of the compendium, opening one when clicked */

/** The creatures matching the search, as last rendered, for picking one with the keyboard */
let shown: Creature[] = [];

export function renderSidebar(): void {
    const list = document.getElementById('creature-list') as HTMLElement;
    const search = (document.getElementById('creature-search') as HTMLInputElement).value.trim().toLowerCase();
    renderFilters();
    const major = getFilter('major');
    const minor = getFilter('minor');

    // The open creature shows as it is being edited, so renaming it shows straight away
    const creatures = state.compendium.creatures.map((creature) => getDraft(creature.uuid) ?? creature);
    shown = creatures.filter((creature) => matches(creature, search)
        && (major === '' || creature.templates.includes(major))
        && (minor === '' || creature.templates.includes(minor)));

    list.replaceChildren(...shown.map(createRow));

    if (shown.length === 0) {
        const empty = document.createElement('li');
        empty.className = 'text-center text-gray-400 py-4 text-sm';
        empty.textContent = creatures.length === 0 ? 'No creatures yet' : 'No results';
        list.appendChild(empty);
    }

    const count = creatures.length === 1 ? '1 creature' : `${creatures.length} creatures`;
    const filtered = search !== '' || major !== '' || minor !== '';
    document.getElementById('creature-count')!.textContent = filtered ? `${shown.length} of ${count}` : count;
}

function getFilter(rank: TypeRank): string {
    return (document.getElementById(`filter-${rank}`) as HTMLSelectElement).value;
}

/** Fills the type filters with the templates of each rank, keeping what is chosen unless it no longer exists */
function renderFilters(): void {
    for (const rank of ['major', 'minor'] as TypeRank[]) {
        const select = document.getElementById(`filter-${rank}`) as HTMLSelectElement;
        const chosen = select.value;
        const options = state.compendium.templates.filter((template) => template.type_rank === rank);

        const any = document.createElement('option');
        any.value = '';
        any.textContent = `Any ${rank} type`;
        select.replaceChildren(any, ...options.map((template) => {
            const option = document.createElement('option');
            option.value = template.code;
            option.textContent = template.name;
            return option;
        }));
        select.value = options.some((template) => template.code === chosen) ? chosen : '';
    }
}

/** Whether a creature matches the search, by its name or creature templates */
function matches(creature: Creature, search: string): boolean {
    return search === ''
        || creature.name.toLowerCase().includes(search)
        || describeType(creature).includes(search)
        || creature.templates.some((code) => getTemplate(code)?.name.toLowerCase().includes(search));
}

function createRow(creature: Creature): HTMLElement {
    const row = cloneTemplate('creature-row-template');
    row.dataset.uuid = creature.uuid;
    row.classList.toggle('active', creature.uuid === state.selected);

    setField(row, 'name', creature.name || 'Unnamed');
    setField(row, 'meta', `${state.sizes[creature.base_size] ?? ''} ${describeType(creature)} · AC ${creature.base_ac} · HP ${creature.base_hp}`);

    row.addEventListener('click', () => selectCreature(creature.uuid));
    row.querySelector('[data-action="delete"]')!.addEventListener('click', (event) => {
        event.stopPropagation();
        openDeleteModal(creature.uuid);
    });
    row.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' && event.target === row) selectCreature(creature.uuid);
    });
    return row;
}

/** Updates the row of the open creature as it is edited, without rebuilding the list */
export function refreshActiveRow(): void {
    const draft = getDraft(state.selected);
    const row = document.querySelector<HTMLElement>(`#creature-list [data-uuid="${state.selected}"]`);
    if (draft === null || row === null) return;

    setField(row, 'name', draft.name || 'Unnamed');
    setField(row, 'meta', `${state.sizes[draft.base_size] ?? ''} ${describeType(draft)} · AC ${draft.base_ac} · HP ${draft.base_hp}`);
}

/**
 * Lets the search be used from the keyboard: "/" focuses it, Enter opens the first match and the arrow keys step
 * through the matches
 */
export function setupSidebarKeys(): void {
    const search = document.getElementById('creature-search') as HTMLInputElement;

    document.addEventListener('keydown', (event) => {
        const target = event.target as HTMLElement;
        const typing = target.closest('input, select, textarea, [contenteditable]') !== null;
        if (event.key === '/' && !typing) {
            event.preventDefault();
            search.focus();
            search.select();
        }
    });

    search.addEventListener('keydown', (event) => {
        if (shown.length === 0) return;

        if (event.key === 'Enter') {
            event.preventDefault();
            selectCreature(shown[0].uuid);
        } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            const index = shown.findIndex((creature) => creature.uuid === state.selected);
            const step = event.key === 'ArrowDown' ? 1 : -1;
            const next = index === -1 ? 0 : (index + step + shown.length) % shown.length;
            selectCreature(shown[next].uuid);
        }
    });
}
