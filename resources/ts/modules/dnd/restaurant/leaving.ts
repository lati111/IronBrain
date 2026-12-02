import {closeModal, openModal} from "../../../components/modal";
import {createTextElement} from "./kitchen/elements";

/** The modal that asks which customers of a group leave the table together */

/** A customer shown in the leaving modal */
export interface Leaver {
    uuid: string;
    name: string;
}

let onConfirm: ((uuids: string[]) => void) | null = null;
let onStay: (() => void) | null = null;

/**
 * Opens the leaving modal for a group at a table, with everyone of it ticked to leave
 * @param tableName The table the group is seated at
 * @param group The customers of the group
 * @param confirm Called with the uuids of the customers that were left ticked
 * @param stay Called when the group is told to stay, which is the same as nobody being ticked
 */
export function openLeavingModal(tableName: string, group: Leaver[], confirm: (uuids: string[]) => void, stay: (() => void) | null = null): void {
    onConfirm = confirm;
    onStay = stay;

    document.getElementById('leaving-modal-title')!.textContent = `Leaving ${tableName}`;
    document.getElementById('leaving-list')!.replaceChildren(...group.map(createLeaver));
    openModal('leaving-modal');
}

/** Sends the ticked customers off */
export function confirmLeaving(): void {
    const ticked = document.querySelectorAll<HTMLInputElement>('#leaving-list input:checked');
    closeModal('leaving-modal');
    onConfirm?.([...ticked].map((input) => input.value));
}

/** Keeps the group at their table */
export function stayLeaving(): void {
    closeModal('leaving-modal');
    onStay?.();
}

/** Creates the ticked row of a customer */
function createLeaver(guest: Leaver): HTMLElement {
    const row = document.createElement('label');
    row.className = 'flex items-center gap-2';

    const input = document.createElement('input');
    input.type = 'checkbox';
    input.value = guest.uuid;
    input.checked = true;
    input.className = 'w-4 h-4';
    row.append(input, createTextElement('span', '', guest.name));
    return row;
}
