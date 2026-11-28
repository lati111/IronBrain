import {closeModal, openModal} from "../../../components/modal";
import {setupDropTarget} from "./shared";
import {createSpan, createTextElement} from "./kitchen/elements";

/** The modal that splits the guests seated at an occupied table into groups, each with their own orders */

/** A guest shown in the grouping modal */
export interface Guest {
    uuid: string;
    name: string;
}

/** A guest already at the table, whose group is fixed */
export interface SeatedGuest extends Guest {
    group: number;
}

/** The drag type of an incoming guest in the modal */
const GUEST_MIME = 'application/x-restaurant-group-guest';

/** The group each incoming guest is put in, by uuid. Guests not in it are still waiting to be dragged into one */
let assignments = new Map<string, number>();
let incoming: Guest[] = [];
let seated: SeatedGuest[] = [];
let onConfirm: ((groups: Record<string, number>) => void) | null = null;

/**
 * Opens the grouping modal for guests that are about to be seated at a table with people on it. They start outside
 * the groups, and are dragged into a group of the table or a new one. Guests left outside join the first group
 * @param tableName The table they are seated at
 * @param guests The guests that are about to be seated
 * @param present The guests already at the table
 * @param confirm Called with the group of each incoming guest, by uuid, once they are confirmed
 */
export function openGroupingModal(tableName: string, guests: Guest[], present: SeatedGuest[], confirm: (groups: Record<string, number>) => void): void {
    incoming = guests;
    seated = present;
    onConfirm = confirm;

    assignments = new Map();

    document.getElementById('grouping-modal-title')!.textContent = `Seat at ${tableName}`;
    renderGroups();
    openModal('grouping-modal');
}

/** Seats the guests in the groups they were put in */
export function confirmGrouping(): void {
    const first = Math.min(...seated.map((guest) => guest.group));
    const groups = Object.fromEntries(incoming.map((guest) => [guest.uuid, assignments.get(guest.uuid) ?? first]));
    closeModal('grouping-modal');
    onConfirm?.(groups);
}

/** Shows the guests still outside the groups, then a column for each group at the table and one that starts a new group */
function renderGroups(): void {
    const pool = document.getElementById('grouping-pool')!;
    pool.replaceChildren(...incoming.filter((guest) => !assignments.has(guest.uuid)).map(createIncomingGuest));

    const numbers = [...new Set([...seated.map((guest) => guest.group), ...assignments.values()])].sort((a, b) => a - b);
    const columns = numbers.map((number) => createGroupColumn(number));
    columns.push(createGroupColumn(Math.max(...numbers) + 1));
    document.getElementById('grouping-groups')!.replaceChildren(...columns);
}

/** Lets guests be dragged back out of their group, to the guests waiting above the groups */
export function initGrouping(): void {
    setupDropTarget(document.getElementById('grouping-pool')!, GUEST_MIME, (uuid) => {
        assignments.delete(uuid);
        renderGroups();
    });
}

/** Creates the column of a group, which takes incoming guests dropped on it. An unused number is a new group */
function createGroupColumn(number: number): HTMLElement {
    const members = incoming.filter((guest) => assignments.get(guest.uuid) === number);
    const present = seated.filter((guest) => guest.group === number);
    const isNew = members.length === 0 && present.length === 0;

    const column = document.createElement('div');
    column.className = 'grouping-group';
    column.dataset.group = String(number);
    column.append(createTextElement('span', 'grouping-group-title', isNew ? 'New group' : `Group ${number}`));
    column.append(...present.map((guest) => createSpan(guest.name, 'grouping-guest present')));
    column.append(...members.map(createIncomingGuest));

    setupDropTarget(column, GUEST_MIME, (uuid) => {
        assignments.set(uuid, number);
        renderGroups();
    });
    return column;
}

/** Creates the chip of an incoming guest, which is dragged to the group it joins */
function createIncomingGuest(guest: Guest): HTMLElement {
    const chip = createSpan(guest.name, 'grouping-guest');
    chip.draggable = true;
    chip.addEventListener('dragstart', (event) => {
        event.dataTransfer!.setData(GUEST_MIME, guest.uuid);
        event.dataTransfer!.effectAllowed = 'move';
    });
    return chip;
}
