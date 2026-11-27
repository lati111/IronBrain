import {getData} from "../../../main";
import {closeModal, init as initModals, openModal} from "../../../components/modal";
import {setupMoneyInput} from "./shared";
import {showDate, shiftDate, showToday} from "./guestlist/date";
import {setupGuestDrop} from "./guestlist/drag";
import {addSuggestedGuest, backToFill, confirmFill, openFillModal, suggestFill} from "./guestlist/fill";
import {createGroup} from "./guestlist/groups";
import {addOrderOption, addRandomGuest, deleteGuest, openPresetModal, saveGuest, switchOrderTab, syncOrderFields} from "./guestlist/guests";
import {openCustomerModal, renderSidebar, saveCustomer} from "./guestlist/sidebar";
import {setGuestlist, state} from "./guestlist/state";

/** The guestlist page: the customers and random guests expected on a day, in groups, and what each guest orders. Its
 * parts live in the guestlist folder */

/** Stretches the board from where it starts to the bottom of the view, so the page itself doesn't scroll */
function fitBoard(): void {
    const board = document.getElementById('guestlist') as HTMLElement;
    const gap = 16;
    board.style.minHeight = `${window.innerHeight - board.getBoundingClientRect().top - window.scrollY - gap}px`;
}

async function init(): Promise<void> {
    const root = document.getElementById('guestlist') as HTMLElement;
    state.apiUrl = root.dataset.apiUrl!;
    state.today = root.dataset.today!;
    fitBoard();
    window.addEventListener('resize', fitBoard);

    initModals();
    document.querySelectorAll<HTMLInputElement>('input[data-money]').forEach(setupMoneyInput);
    setupGuestDrop(document.getElementById('guestlist-main') as HTMLElement, null);

    const response = await getData(state.apiUrl);
    setGuestlist(response.data);
}

(<any>window).init              = init;
(<any>window).showDate          = showDate;
(<any>window).shiftDate         = shiftDate;
(<any>window).showToday         = showToday;
(<any>window).createGroup       = createGroup;
(<any>window).openFillModal     = openFillModal;
(<any>window).suggestFill       = suggestFill;
(<any>window).addSuggestedGuest = addSuggestedGuest;
(<any>window).backToFill        = backToFill;
(<any>window).confirmFill       = confirmFill;
(<any>window).renderSidebar     = renderSidebar;
(<any>window).openCustomerModal = openCustomerModal;
(<any>window).saveCustomer      = saveCustomer;
(<any>window).openPresetModal   = openPresetModal;
(<any>window).addRandomGuest    = addRandomGuest;
(<any>window).saveGuest         = saveGuest;
(<any>window).deleteGuest       = deleteGuest;
(<any>window).syncOrderFields   = syncOrderFields;
(<any>window).addOrderOption    = addOrderOption;
(<any>window).switchOrderTab    = switchOrderTab;
(<any>window).openModal         = openModal;
(<any>window).closeModal        = closeModal;
