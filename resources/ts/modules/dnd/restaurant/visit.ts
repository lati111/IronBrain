import {closeModal, openModal} from "../../../components/modal";

/** The modal where the owner changes when a group leaves and whether they stay on for another meal */

let onConfirm: ((endsAt: string, stays: string) => void) | null = null;

/**
 * Opens the visit modal for a group at a table
 * @param tableName The table the group is seated at
 * @param endsAt When the group plans to leave, as H:i
 * @param extendable Whether the group can be told to stay on, which only a group with a visit can
 * @param confirm Called with the time to leave at, and '1' to stay on, '0' to leave when done, or '' to leave it up to them
 */
export function openVisitModal(tableName: string, endsAt: string, extendable: boolean, confirm: (endsAt: string, stays: string) => void): void {
    onConfirm = confirm;

    document.getElementById('visit-modal-title')!.textContent = `Visit of ${tableName}`;
    (document.getElementById('visit-ends-at') as HTMLInputElement).value = endsAt;
    (document.getElementById('visit-extends') as HTMLSelectElement).value = '';
    document.getElementById('visit-extends-field')!.classList.toggle('hidden', !extendable);
    openModal('visit-modal');
}

/** Hands the entered time and choice on */
export function confirmVisit(): void {
    const form = document.getElementById('visit-form') as HTMLFormElement;
    if (!form.reportValidity()) return;

    const data = new FormData(form);
    closeModal('visit-modal');
    onConfirm?.(data.get('ends_at') as string, data.get('extends') as string);
}
