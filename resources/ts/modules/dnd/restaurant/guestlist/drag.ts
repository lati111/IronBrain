import {setupDropTarget} from "../shared";
import {addCustomer, moveGuest} from "./guests";

/** Dragging customers from the sidebar and guests between the groups of the guestlist */

/** Drag type for guests on the list, which are dropped on a group or on the unassigned guests */
export const GUEST_MIME = 'application/x-restaurant-guest';
/** Drag type for customers in the sidebar, which are dropped on a group or on the unassigned guests */
export const CUSTOMER_MIME = 'application/x-restaurant-customer';

/**
 * Makes an element draggable as a guest or customer
 * @param element The element to drag
 * @param mime The drag type
 * @param uuid The uuid of the guest or customer the drop target gets
 */
export function setupGuestDrag(element: HTMLElement, mime: string, uuid: string): void {
    element.draggable = true;
    element.addEventListener('dragstart', (event) => {
        event.dataTransfer!.setData(mime, uuid);
        // A customer is added to the list, while a guest is moved around it
        event.dataTransfer!.effectAllowed = mime === CUSTOMER_MIME ? 'copy' : 'move';
    });
}

/**
 * Makes a group, or the unassigned guests, take dropped guests and customers
 * @param element The element to drop on
 * @param groupUuid The uuid of the group, or null for the unassigned guests
 */
export function setupGuestDrop(element: HTMLElement, groupUuid: string | null): void {
    setupDropTarget(element, GUEST_MIME, (uuid) => moveGuest(uuid, groupUuid));
    setupDropTarget(element, CUSTOMER_MIME, (uuid) => addCustomer(uuid, groupUuid));
}
