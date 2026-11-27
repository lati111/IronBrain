import {closeModal, openModal} from "../../../../components/modal";
import {postOnce} from "../shared";
import {cloneTemplate} from "../dom";
import {showDate} from "./date";
import {CUSTOMER_MIME, setupGuestDrag} from "./drag";
import {addCustomer} from "./guests";
import {state} from "./state";

/** The sidebar listing the customers of the restaurant, who are added to the day by dragging or with a button, and the
 * modal to create a customer */

/** Lists the customers matching the search, marking those already on the list of the shown day */
export function renderSidebar(): void {
    const search = (document.getElementById('customer-search') as HTMLInputElement).value.trim().toLowerCase();
    const listed = new Set([...state.guestlist.groups.flatMap((group) => group.guests), ...state.guestlist.unassigned]
        .map((guest) => guest.customer_uuid));
    const customers = state.guestlist.customers.filter((customer) => customer.name.toLowerCase().includes(search));

    const list = document.getElementById('customer-list') as HTMLElement;
    list.replaceChildren();
    for (const customer of customers) {
        const row = cloneTemplate('customer-template');
        row.querySelector('[data-field="name"]')!.textContent = customer.name;
        row.title = customer.description ?? '';

        const add = row.querySelector('[data-action="add-customer"]') as HTMLButtonElement;
        if (listed.has(customer.uuid)) {
            row.classList.add('listed');
            add.classList.add('hidden');
        } else {
            setupGuestDrag(row, CUSTOMER_MIME, customer.uuid);
            add.addEventListener('click', () => addCustomer(customer.uuid, null));
        }
        list.append(row);
    }

    document.getElementById('customer-count')!.textContent = `${customers.length} of ${state.guestlist.customers.length} customers`;
}

/** Opens the modal to create a customer */
export function openCustomerModal(): void {
    (document.getElementById('customer-form') as HTMLFormElement).reset();
    openModal('customer-modal');
}

/** Creates the customer in the modal and shows them in the sidebar */
export async function saveCustomer(): Promise<void> {
    const form = document.getElementById('customer-form') as HTMLFormElement;
    if (!form.reportValidity()) return;

    const url = (document.getElementById('guestlist') as HTMLElement).dataset.customerUrl!;
    const response = await postOnce(url, JSON.stringify(Object.fromEntries(new FormData(form).entries())));
    if (!response?.ok) return;

    response.announce();
    closeModal('customer-modal');
    await showDate(state.date);
}
