import {getData} from "../../../main";
import {openModal, init as initModals, closeModal} from "../../../components/modal";
import {formatMoney, formatSatisfaction, postOnce, restoreSidebar, setField, setupDropTarget, setupMoneyInput, showWhileDragging, submitForm, toggleSidebar} from "./shared";
import {confirmGrouping, Guest, initGrouping, openGroupingModal, SeatedGuest} from "./grouping";
import {initKitchen} from "./kitchen";
import {confirmLeaving, openLeavingModal, stayLeaving} from "./leaving";
import {cloneTemplate, createTextElement, pluralize} from "./kitchen/elements";
import {addMenuSeparator, toggleMenu} from "./kitchen/menu";
import {initEvents, renderEventLog, renderNotifications} from "./kitchen/events";
import {describeOrder, openBill, openOrderDetails} from "./kitchen/order-details";
import {getCustomerTone} from "./kitchen/order-status";
import {getAddButton, initSidebar, KitchenTab, renderKitchenTab, renderSidebarList} from "./kitchen/sidebar";
import {
    canControl, getServiceState, isOnline, isPlayer, mayWait, mayWaitAny, onServiceState, post as postService, postParameters, refreshServiceState,
} from "./kitchen/state";
import {assignWaiter, getTableOrders, getWaiter, renderTableService} from "./kitchen/tables";
import {setTooltip, TooltipContent} from "./kitchen/tooltip";
import {LogEvent, Order, ServiceState} from "./kitchen/types";
import {openOrderModal, SeatedCustomer} from "./orders";
import {describePhase} from "./phases";
import "./shift";
import {confirmVisit, openVisitModal} from "./visit";

interface Room {
    uuid: string;
    name: string;
}

interface Table {
    uuid: string;
    name: string;
    capacity: number;
    room_uuid: string | null;
    /** The cleaning skill of whoever cleaned the table, until a group is seated, or null while it isn't clean */
    clean_bonus: number | null;
}

interface Customer {
    uuid: string;
    /** The real name, or for players the hidden name until it is revealed */
    name: string;
    revealed: boolean;
    /** Whether they are a random guest from the guestlist, rather than a customer of the restaurant */
    temporary: boolean;
    /** What players see until the name is revealed, only sent to whoever runs the restaurant */
    hidden_name?: string | null;
    description: string | null;
    /** What they went through at the restaurant, which is null for temporary customers */
    history: CustomerHistory | null;
    /** Both null while the customer is not seated */
    table_uuid: string | null;
    seat: number | null;
    /** The group they are in at their table, which has its own orders. Null while they are not seated */
    group: number | null;
    /** Waiting at the entrance to be seated, since when in the restaurant's time */
    at_entrance: boolean;
    entered_at: string | null;
    /** Where a waiter is taking them from the entrance, while they are on their way there */
    seating: {table_uuid: string, seat: number, group: number | null} | null;
    /** The guestlist group they arrived with, when it was more than one customer. Its party is seated together */
    party_uuid: string | null;
    /** What they plan for their visit, only sent to whoever runs the restaurant. Null when they aren't on one */
    visit?: Visit | null;
    /** Whether they leave within half an hour, which is all players get to know of their visit */
    leaving_soon?: boolean;
}

/** What a recurring customer went through at the restaurant */
interface CustomerHistory {
    visits: number;
    /** The average of what their portions were rated, or null while none was */
    satisfaction: number | null;
    tips: number;
    dismissals: number;
}

/** What a customer plans to do during their visit, with times as H:i */
interface Visit {
    stage: 'eating' | 'ordering' | 'final' | 'bill' | 'leaving';
    /** When they plan to leave */
    ends_at: string;
    /** When they order again, once they stay on */
    at: string | null;
    /** The meal they are on, or the one they stay on for */
    meal: 'main' | 'lunch' | 'extended';
    /** Whether they were brought something of their latest round */
    served: boolean;
}

/** A group of guests from the guestlist, which can be sent to the entrance */
interface GuestGroup {
    uuid: string;
    phase: string;
    guests: {uuid: string, name: string, quantity: number}[];
    /** When the group arrives during service, once that is known */
    arrives_at: string | null;
    /** Whether the group already arrived today */
    added: boolean;
}

interface Floor {
    rooms: Room[];
    tables: Table[];
    customers: Customer[];
    /** The guestlist's groups, which only whoever runs the restaurant gets */
    guest_groups?: GuestGroup[];
}

/** Where a dragged customer comes from: the entrance, or the seat they are seated on */
interface DraggedCustomer {
    uuid: string;
    seated: boolean;
}

const CUSTOMER_MIME = 'application/x-restaurant-customer';

/** The drag type of a party waiting at the entrance, which is seated at a table in one go */
const PARTY_MIME = 'application/x-restaurant-party';

/** The sidebar lists the events, the customers and the guestlist, and what comes with the kitchen's state */
type SidebarTab = 'events' | 'customer' | 'guestlist' | KitchenTab;
let activeTab: SidebarTab = 'events';

let apiUrl = '';
let serviceUrl = '';
let floor: Floor = {rooms: [], tables: [], customers: []};
/** The floor last taken from the service state, so showing that state again doesn't undo a change made since */
let fetchedFloor: Floor | null = null;
/** The uuid of the customer whose description is being written */
let describing: string | null = null;
/** The uuids of the seated customers a player picked to dismiss */
const picked = new Set<string>();

/** The customers waiting at the entrance, in order of arrival */
function getEntrance(): Customer[] {
    return floor.customers.filter((customer) => customer.at_entrance)
        .sort((a, b) => (a.entered_at ?? '').localeCompare(b.entered_at ?? ''));
}

//| Initialisation

async function init(): Promise<void> {
    const root = document.getElementById('service') as HTMLElement;
    apiUrl = root.dataset.apiUrl!;
    serviceUrl = root.dataset.serviceUrl!;

    initModals();
    initGrouping();
    initSidebar();
    setupMoneyInput(document.querySelector<HTMLInputElement>('#customer-create-form input[name="tip_cap"]')!);
    const kitchen = initKitchen(root.dataset.serviceUrl!);

    initEvents(openEvent, showEvents, () => activeTab === 'events' && !document.getElementById('inventory-sidebar')!.classList.contains('collapsed'));
    // Tables show their orders, and the sidebar the ingredients, which come with the kitchen's state
    onServiceState((state: ServiceState & {floor?: Floor}) => {
        // The floor comes along when the service is fetched in full, so one refresh keeps both up to date
        if (state.floor !== undefined && state.floor !== fetchedFloor) {
            fetchedFloor = floor = state.floor;
            render();
        } else {
            renderFloor();
            renderDismissal();
            if (activeTab !== 'customer') renderSidebar();
        }
        renderNotifications();
        offerOrder();
        offerLeaving();
    });

    // Everyone starts on the events. Players have the sidebar closed to leave the floor and kitchen the room, so they
    // are notified of events instead
    restoreSidebar('dnd-restaurant-service-sidebar-collapsed', root.dataset.player === '1');

    setupDropTarget(document.querySelector('#service-entrance') as HTMLElement, CUSTOMER_MIME, (data) => {
        const customer = JSON.parse(data) as DraggedCustomer;
        if (customer.seated) {
            seatCustomer(customer.uuid, null, null, true);
        }
    }, () => !isPlayer());

    const edge = document.getElementById('discard-edge') as HTMLElement;
    setupDropTarget(edge, CUSTOMER_MIME, (data) => {
        const customer = JSON.parse(data) as DraggedCustomer;
        if (customer.seated) {
            askWhoLeaves(customer.uuid);
        } else {
            moveToEntrance(customer.uuid, false);
        }
    }, () => !isPlayer());
    showWhileDragging(edge, CUSTOMER_MIME);
    showWhileDragging(document.getElementById('service-entrance') as HTMLElement, CUSTOMER_MIME);

    await kitchen;
}

function setFloor(data: Floor): void {
    floor = data;
    render();
    offerLeaving();
}

//| Rendering

function render(): void {
    renderSidebar();
    renderEntrance();
    renderFloor();
    renderDismissal();
}

function renderSidebar(): void {
    if (activeTab === 'events') {
        renderEventLog();
        return;
    }

    if (activeTab === 'guestlist') {
        renderGuestlist();
        return;
    }

    if (activeTab !== 'customer') {
        renderKitchenTab(activeTab);
        return;
    }

    renderSidebarList(floor.customers, (customer) => customer.name, 'No customers yet', (row, customer) => {
        const plan = describeVisit(customer);
        const hidden = customer.revealed || isPlayer() ? null : `Players see ${describeHiddenName(customer)}`;
        setField(row, 'meta', [describeLocation(customer), plan, hidden].filter((part) => part !== null).join(' · '));
        row.title = customer.description ?? '';

        // Whoever runs the restaurant reveals a customer's real name to the players, or hides it again
        if (!isPlayer()) {
            const toggle = document.createElement('button');
            toggle.className = 'interactive px-2 text-xs';
            toggle.textContent = customer.revealed ? 'Hide' : 'Reveal';
            toggle.title = customer.revealed ? `Show players ${describeHiddenName(customer)} again` : `Show players ${customer.name}`;
            toggle.addEventListener('click', () => setRevealed(customer.uuid, !customer.revealed));
            getAddButton(row).before(toggle);
        }

        // Players keep their own notes on the customers of the restaurant, which random guests don't stay around for
        if (isPlayer() && !customer.temporary) {
            const describe = document.createElement('button');
            describe.className = 'interactive px-2 text-xs';
            describe.textContent = 'Describe';
            describe.dataset.dusk = 'customer-describe';
            describe.addEventListener('click', () => openDescriptionModal(customer));
            getAddButton(row).before(describe);
        }

        // Only customers that aren't on the floor yet can be brought to the entrance
        const addButton = getAddButton(row);
        addButton.classList.toggle('hidden', customer.table_uuid !== null || customer.at_entrance);
        addButton.addEventListener('click', () => moveToEntrance(customer.uuid, true));
    });
}

/** Lists the guestlist's groups under the phase they arrive in, each of which can be sent to the entrance early. Groups that arrived are hidden */
function renderGuestlist(): void {
    const waiting = (floor.guest_groups ?? []).filter((group) => !group.added);
    renderSidebarList(waiting, (group) => group.guests.map((guest) => guest.quantity > 1 ? `${guest.quantity}x ${guest.name}` : guest.name).join(', ') || 'Empty group', 'The guestlist is empty', (row, group) => {
        const customers = group.guests.reduce((total, guest) => total + guest.quantity, 0);
        setField(row, 'meta', `${group.arrives_at !== null ? `Arrives ${group.arrives_at}` : 'No arrival time yet'} · ${pluralize(customers, 'guest', 'guests')}${customers > 1 ? ', seated together' : ''}`);
        row.dataset.phase = group.phase;

        const strike = document.createElement('button');
        strike.className = 'interactive px-2 text-xs';
        strike.textContent = '×';
        strike.title = 'Remove from the guestlist, so they do not arrive';
        strike.addEventListener('click', () => strikeGuestGroup(group.uuid));

        const arrival = document.createElement('input');
        arrival.type = 'time';
        arrival.className = 'interactive px-1 text-xs';
        arrival.value = group.arrives_at ?? '';
        arrival.title = 'The time they arrive at';
        arrival.addEventListener('change', () => setGuestGroupArrival(group.uuid, arrival.value));

        const addButton = getAddButton(row);
        addButton.after(arrival, strike);
        addButton.title = 'Send to the entrance now';
        addButton.addEventListener('click', () => addGuestGroup(group.uuid));
    });

    // Each phase is listed under its own heading
    const list = document.getElementById('inventory-list') as HTMLElement;
    let phase: string | undefined;
    for (const row of Array.from(list.querySelectorAll<HTMLElement>('[data-phase]'))) {
        if (row.dataset.phase === phase) continue;

        phase = row.dataset.phase;
        row.before(createTextElement('li', 'guestlist-phase', describePhase(phase!)));
    }
}

function switchTab(tab: SidebarTab): void {
    activeTab = tab;
    document.querySelectorAll<HTMLElement>('.inventory-tab[data-tab]').forEach((button) => {
        button.classList.toggle('active', button.dataset.tab === tab);
    });

    // New ingredients are made on the management page, so only customers can be created here
    document.getElementById('customer-create-button')?.classList.toggle('hidden', tab !== 'customer');
    renderSidebar();
    renderNotifications();
}

/** Expands the sidebar on its events tab */
function showEvents(): void {
    if (document.getElementById('inventory-sidebar')!.classList.contains('collapsed')) toggleSidebar();
    switchTab('events');
}

//| Opening events

/** Opens what an event was about: an order or its bill in a modal, and a customer or meal is pointed out */
async function openEvent(event: LogEvent): Promise<void> {
    if (event.subject_uuid === null) return;

    if (event.subject_type === 'customer' || event.subject_type === 'meal') {
        pointOut(event.subject_type, event.subject_uuid);
        return;
    }

    const order = getServiceState()?.orders.find((candidate) => candidate.uuid === event.subject_uuid);
    const table = floor.tables.find((candidate) => candidate.uuid === order?.table_uuid);
    if (event.subject_type === 'order' && order !== undefined && table !== undefined) {
        openOrderDetails(order, {uuid: table.uuid, name: table.name}, getSeatedCustomers(table, order.group));
        return;
    }

    // An order that is done is only left as its bill
    try {
        const response = await getData(`${serviceUrl}/order/${event.subject_uuid}/bill`);
        openBill(response.data.bill);
    } catch {
        // The order was cancelled, so there is no bill to show
    }
}

/** Scrolls to a customer or meal on the page and has it flash */
function pointOut(type: 'customer' | 'meal', uuid: string): void {
    const element = document.querySelector<HTMLElement>(`[data-${type}="${uuid}"]`);
    if (element === null) return;

    element.scrollIntoView({block: 'center', behavior: 'smooth'});
    element.classList.add('event-pointed');
    setTimeout(() => element.classList.remove('event-pointed'), 2000);
}

function renderEntrance(): void {
    const container = document.querySelector('#service-entrance [data-items]') as HTMLElement;
    container.replaceChildren();

    const waiting = getEntrance();
    const parties = new Set<string>();
    for (const customer of waiting) {
        if (customer.party_uuid === null) {
            container.append(createCustomerChip(customer));
            continue;
        }

        // A party is shown where its first customer waits
        if (parties.has(customer.party_uuid)) continue;
        parties.add(customer.party_uuid);
        container.append(createPartyElement(customer.party_uuid, waiting.filter((member) => member.party_uuid === customer.party_uuid)));
    }

    // An empty entrance is hidden, though it still shows while a customer is dragged so they can be put back there
    document.getElementById('service-entrance')!.classList.toggle('empty', waiting.length === 0);
}

function renderFloor(): void {
    const container = document.getElementById('service-rooms') as HTMLElement;
    container.replaceChildren();

    for (const room of floor.rooms) {
        const tables = floor.tables.filter((table) => table.room_uuid === room.uuid);
        if (tables.length > 0) {
            container.appendChild(createRoomSection(room.name, tables));
        }
    }

    // Tables that haven't been placed in a room can still be served
    const unplaced = floor.tables.filter((table) => table.room_uuid === null);
    if (unplaced.length > 0) {
        container.appendChild(createRoomSection('Not in a room', unplaced));
    }

    document.getElementById('service-empty')!.classList.toggle('hidden', floor.tables.length > 0);
}

function createRoomSection(name: string, tables: Table[]): HTMLElement {
    const section = cloneTemplate('room-template');

    const capacity = tables.reduce((total, table) => total + table.capacity, 0);
    const seated = floor.customers.filter((customer) => tables.some((table) => table.uuid === customer.table_uuid)).length;
    setField(section, 'name', name);
    setField(section, 'occupancy', `${seated} / ${capacity} seated`);

    const container = section.querySelector('[data-tables]') as HTMLElement;
    for (const table of tables) {
        container.appendChild(createTableElement(table));
    }

    return section;
}

//| Tables

function createTableElement(table: Table): HTMLElement {
    const element = cloneTemplate('table-template');
    const seatedHere = floor.customers.filter((customer) => customer.table_uuid === table.uuid);

    setField(element, 'name', table.name);
    setField(element, 'occupancy', `${seatedHere.length} / ${table.capacity}`);

    const seats = element.querySelector('[data-seats]') as HTMLElement;
    for (let number = 1; number <= table.capacity; number++) {
        const occupant = seatedHere.find((customer) => customer.seat === number) ?? null;
        seats.appendChild(createSeatElement(table, number, occupant));
    }

    // Clicking the table, rather than one of its seats, opens its menu. Players only get the orders from it, unless
    // their employees wait the table
    element.addEventListener('click', (event) => {
        if ((event.target as Element).closest('.service-seat') !== null) return;
        openTableMenu(table, element);
    });

    // A party takes seats at the table together, wherever on the table it is dropped
    setupDropTarget(element, PARTY_MIME, (uuid) => {
        const members = floor.customers.filter((customer) => customer.party_uuid === uuid && customer.at_entrance && customer.seating === null);
        if (!isOccupied(table)) return seatParty(uuid, table.uuid, {});
        openGroupingModal(table.name, members.map(toGuest), getPresentGuests(table), (groups) => seatParty(uuid, table.uuid, groups));
    }, () => mayWait(table.uuid));

    renderTableService(element, table, seatedHere.length > 0);
    return element;
}

function openTableMenu(table: Table, anchor: HTMLElement): void {
    const orders = getTableOrders(table);
    const status = orders.length === 0 ? table.name : `${table.name}: ${pluralize(orders.length, 'order', 'orders')}`;

    const orderTable = {uuid: table.uuid, name: table.name};
    const waiter = getWaiter(table);
    const groups = [...new Set(floor.customers.filter((customer) => customer.table_uuid === table.uuid).map((customer) => customer.group ?? 1))]
        .sort((a, b) => a - b);

    toggleMenu(anchor, waiter !== null ? `${status} · ${waiter.name}` : `${status} · no waiter`, (option, options) => {
        // Orders are taken by the table's waiter, one at a time, and noted down once they have taken it: by the player
        // of the waiter, or by whoever runs the service. Players send their waiter to take one, and move their own
        // employees around
        // Each group at the table orders for itself, so its options say which group they are for
        // Players who don't wait the table only look at its orders
        for (const group of mayWait(table.uuid) ? groups : []) {
            addMenuSeparator(options);
            const forGroup = orders.filter((order) => order.group === group);
            const suffix = groups.length > 1 ? ` (group ${group})` : '';
            const taken = forGroup.find((order) => order.status === 'taken');
            if (taken !== undefined && mayWait(table.uuid)) {
                option(`Note down order${suffix}`, () => openOrderModal(orderTable, getSeatedCustomers(table, group), taken));
            }
            // A group that asked for the bill has it taken by the waiter, and accepts it once it is taken
            const billed = forGroup.find((order) => order.bill_requested);
            if (billed !== undefined && waiter !== null && mayWait(table.uuid)) {
                if (billed.bill_taken) {
                    option(`Accept bill${suffix}`, () => openOrderDetails(billed, orderTable, getSeatedCustomers(table, group)));
                } else if (!isTakingBill(billed)) {
                    option(`Take bill${suffix}`, () => postService(`/order/${billed.uuid}/take-bill`));
                }
            }
            if (waiter === null || forGroup.some((order) => order.status === 'taking' || order.status === 'taken')) continue;

            option(`Take order${suffix}`, () => startOrder(table, group));
            // A group that has ordered before orders again on its latest order
            const latest = forGroup[forGroup.length - 1];
            if (latest !== undefined && mayWait(table.uuid)) {
                option(`Order again${suffix}`, () => postService(`/order/${latest.uuid}/reorder`));
            }
        }

        // Whoever runs the service changes when a group leaves and whether they stay on, at any time
        for (const group of isPlayer() ? [] : groups) {
            const members = floor.customers.filter((customer) => customer.table_uuid === table.uuid && (customer.group ?? 1) === group);
            addMenuSeparator(options);
            option(`Change visit${groups.length > 1 ? ` (group ${group})` : ''}`, () => editVisit(members));
        }

        addMenuSeparator(options);
        for (const order of [...orders].sort((a, b) => a.group - b.group)) {
            const suffix = groups.length > 1 ? ` (group ${order.group})` : '';
            option(`Order of ${order.ordered_at}${suffix} — ${describeOrder(order)}`,
                () => openOrderDetails(order, orderTable, getSeatedCustomers(table, order.group)));
        }

        addMenuSeparator(options);
        if (waiter !== null && canControl(waiter)) {
            option(`Remove ${waiter.name}`, () => assignWaiter(table, null));
        }
    });
}

//| Taking orders

/** The taken orders whose modal was closed without noting them down, by uuid and round, which aren't offered again until reloading */
const putOffOrders = new Set<string>();
/** The key of the taken order the order modal was opened for by itself, to tell when it was closed without being noted down */
let offeredOrder: string | null = null;

/** Gets what puts a round of an order off, as a table that orders again has its order taken again */
function getOrderKey(order: Order): string {
    return `${order.uuid}:${order.round}`;
}

/** Sends the table's waiter to take the order of a group, after which what was ordered is noted down */
async function startOrder(table: Table, group: number): Promise<void> {
    await postService('/order', JSON.stringify({table_uuid: table.uuid, group}));
}

/** Whether a waiter is on their way to take the bill of an order */
function isTakingBill(order: Order): boolean {
    return getServiceState()?.waiting.some((job) => job.billing && job.order_uuid === order.uuid) ?? false;
}

/** Whether an order is waiting on its waiter's player, to be noted down once taken or to have its bill accepted once taken */
function isOffered(order: Order): boolean {
    return order.status === 'taken' || order.bill_taken;
}

/**
 * Whether the one looking is offered the order modal for a taken order: the player of the table's waiter while they
 * have the page open, otherwise whoever runs the service, who can always note an order down from the table's menu
 */
function isOfferedOrder(table: Table): boolean {
    const viewer = getServiceState()?.viewer;
    const player = getWaiter(table)?.player_uuid ?? null;
    const playerHere = player !== null && isOnline(player);

    return playerHere ? viewer?.user_uuid === player : !isPlayer();
}

/**
 * Opens the order modal for an order the waiter is done taking, so what was ordered can be noted down, or the details
 * of an order whose bill the waiter took, so it can be accepted. Closing it puts that order off, after which it is
 * still done from the table's menu. It is offered to the waiter's player while they are online, and to whoever runs
 * the service otherwise, and never on top of another modal
 */
function offerOrder(): void {
    const orders = getServiceState()?.orders ?? [];
    const open = document.querySelector('.modal:not(.hidden)') !== null;
    if (offeredOrder !== null && !open) {
        if (orders.some((order) => getOrderKey(order) === offeredOrder && isOffered(order))) {
            putOffOrders.add(offeredOrder);
        }
        offeredOrder = null;
    }

    if (open) return;

    const order = orders.find((candidate: Order) => isOffered(candidate) && !putOffOrders.has(getOrderKey(candidate))
        && floor.tables.some((table) => table.uuid === candidate.table_uuid && isOfferedOrder(table)));
    const table = order !== undefined ? floor.tables.find((candidate) => candidate.uuid === order.table_uuid) : undefined;
    if (order === undefined || table === undefined) return;

    offeredOrder = getOrderKey(order);
    const tableInfo = {uuid: table.uuid, name: table.name};
    const customers = getSeatedCustomers(table, order.group);
    if (order.bill_taken) {
        openOrderDetails(order, tableInfo, customers);
    } else {
        openOrderModal(tableInfo, customers, order);
    }
}

/** The customers of a group seated at a table, in the order of their seats */
function getSeatedCustomers(table: Table, group: number): SeatedCustomer[] {
    return floor.customers
        .filter((customer) => customer.table_uuid === table.uuid && (customer.group ?? 1) === group)
        .sort((a, b) => (a.seat ?? 0) - (b.seat ?? 0))
        .map((customer) => ({uuid: customer.uuid, name: customer.name}));
}

function createSeatElement(table: Table, number: number, occupant: Customer | null): HTMLElement {
    const seat = cloneTemplate('seat-template');
    setField(seat, 'number', String(number));
    seat.title = `${table.name}, seat ${number}`;

    if (occupant !== null) {
        seat.classList.add('occupied');
        seat.appendChild(createCustomerChip(occupant));
    }

    // A seat is kept for a customer a waiter is bringing over
    const coming = floor.customers.find((customer) => customer.seating?.table_uuid === table.uuid && customer.seating.seat === number) ?? null;
    if (occupant === null && coming !== null) {
        seat.classList.add('reserved');
        seat.title = `${table.name}, seat ${number}: kept for ${coming.name}`;
    }

    // Only free seats take customers, who players seat at the tables their employees wait
    setupDropTarget(seat, CUSTOMER_MIME, (data) => {
        const customer = JSON.parse(data) as DraggedCustomer;
        const dragged = getCustomer(customer.uuid);
        if (dragged === null || dragged.table_uuid === table.uuid || !isOccupied(table)) return seatCustomer(customer.uuid, table.uuid, number, false);
        openGroupingModal(table.name, [toGuest(dragged)], getPresentGuests(table), (groups) => seatCustomer(customer.uuid, table.uuid, number, false, groups[customer.uuid]));
    }, () => !seat.classList.contains('occupied') && !seat.classList.contains('reserved') && mayWait(table.uuid));

    return seat;
}

function createCustomerChip(customer: Customer): HTMLElement {
    const chip = cloneTemplate('customer-chip-template');
    chip.dataset.customer = customer.uuid;

    setField(chip, 'name', customer.name);
    setTooltip(chip, describeCustomerDetails(customer));
    // A seated customer is ringed in the colour of the order they are a part of
    const tone = customer.table_uuid !== null ? getCustomerTone(customer.uuid, customer.table_uuid, customer.group) : null;
    if (tone !== null) chip.classList.add(`order-${tone}`);
    chip.classList.toggle('temporary', customer.temporary);
    // The group number sits on the top right of the chip
    const badge = chip.querySelector('[data-group]') as HTMLElement;
    badge.textContent = String(customer.group ?? '');
    badge.classList.toggle('hidden', customer.group === null);

    // Whoever runs the restaurant sees which customers the players don't know the name of yet
    if (!customer.revealed && !isPlayer()) {
        chip.classList.add('unrevealed');
    }

    // A customer a waiter is bringing over shows where they are going
    const seating = customer.seating;
    if (seating !== null) {
        const table = floor.tables.find((candidate) => candidate.uuid === seating.table_uuid);
        setField(chip, 'name', `${customer.name} → ${table?.name ?? 'a table'}`);
        chip.classList.add('on-the-way');
    }

    // Players pick seated customers to dismiss them
    if (isPlayer() && customer.table_uuid !== null && seating === null) {
        chip.classList.toggle('picked', picked.has(customer.uuid));
        chip.addEventListener('click', () => togglePicked(customer.uuid));
    }

    // Customers are seated by whoever runs the floor, and by players from the entrance at the tables they wait, where a
    // party is dragged as a whole. The attribute is removed rather than set to false, as false would also stop the party
    // box around the chip from being dragged by it
    if (isPlayer() && !(customer.at_entrance && customer.party_uuid === null && mayWaitAny())) {
        chip.removeAttribute('draggable');
        return chip;
    }

    chip.addEventListener('dragstart', (event) => {
        const data: DraggedCustomer = {uuid: customer.uuid, seated: customer.table_uuid !== null};
        event.dataTransfer!.setData(CUSTOMER_MIME, JSON.stringify(data));
        event.dataTransfer!.effectAllowed = 'move';
    });

    return chip;
}

/**
 * Builds the box a party waits at the entrance in, which is dragged to a table to seat all of them
 * @param uuid The uuid of the group the party arrived as
 * @param members The customers of the party that are still waiting
 * @return The box, with the chips of its customers
 */
function createPartyElement(uuid: string, members: Customer[]): HTMLElement {
    const box = document.createElement('div');
    box.className = 'service-party';
    box.style.setProperty('--party-hue', String(getPartyHue(uuid)));
    box.title = `Party of ${members.length}, drag to a table to seat them together`;
    box.append(createTextElement('span', 'service-party-label', `Party of ${members.length}`), ...members.map(createCustomerChip));

    // Players seat parties at the tables their employees wait, as they do customers
    if (isPlayer() && !mayWaitAny()) return box;

    box.draggable = true;
    box.addEventListener('dragstart', (event) => {
        // A customer of the party that is dragged by themselves is seated alone
        if (event.target !== box) return;

        event.dataTransfer!.setData(PARTY_MIME, uuid);
        event.dataTransfer!.effectAllowed = 'move';
    });
    return box;
}

/** Gets the hue a party is marked with, which is the same for everyone of it */
function getPartyHue(uuid: string): number {
    let hash = 0;
    for (const character of uuid) hash = (hash * 31 + character.charCodeAt(0)) % 360;
    return hash;
}

//| Entrance

/** Brings a customer to the entrance to wait there, or sends them off the floor */
async function moveToEntrance(uuid: string, atEntrance: boolean): Promise<void> {
    const formData = new FormData();
    formData.append('at_entrance', atEntrance ? '1' : '0');

    try {
        const response = await postOnce(`${apiUrl}/customer/${uuid}/entrance`, formData);
        if (response?.ok) setFloor(response.data.floor);
    } catch {
        // The error has already been shown to the user
    }
}

/** Sends a group from the guestlist to the entrance */
async function addGuestGroup(uuid: string): Promise<void> {
    try {
        const response = await postOnce(`${apiUrl}/guestgroup/${uuid}/add`);
        if (!response?.ok) return;

        response.announce();
        setFloor(response.data.floor);
    } catch {
        // The error has already been shown to the user
    }
}

/** Sets the exact time a group from the guestlist arrives at */
async function setGuestGroupArrival(uuid: string, time: string): Promise<void> {
    if (time === '') return;

    const formData = new FormData();
    formData.append('arrives_at', time);

    try {
        const response = await postOnce(`${apiUrl}/guestgroup/${uuid}/arrival`, formData);
        if (response?.ok) setFloor(response.data.floor);
    } catch {
        // The error has already been shown to the user
    }
}

/** Strikes a group from the guestlist, so its guests never arrive */
async function strikeGuestGroup(uuid: string): Promise<void> {
    try {
        const response = await postOnce(`${apiUrl}/guestgroup/${uuid}/strike`);
        if (!response?.ok) return;

        response.announce();
        setFloor(response.data.floor);
    } catch {
        // The error has already been shown to the user
    }
}

//| Seating

/**
 * Seats a customer on a seat, or unseats them when no table is given
 * @param toEntrance Whether an unseated customer goes back to the entrance, rather than leaving the floor
 */
async function seatCustomer(uuid: string, tableUuid: string | null, seat: number | null, toEntrance: boolean, group: number | null = null): Promise<void> {
    const formData = new FormData();
    if (tableUuid !== null && seat !== null) {
        formData.append('table_uuid', tableUuid);
        formData.append('seat', String(seat));
        if (group !== null) formData.append('group', String(group));
    } else if (toEntrance) {
        formData.append('to_entrance', '1');
    }

    try {
        const response = await postOnce(`${apiUrl}/customer/${uuid}/seat`, formData);
        if (!response?.ok) return;

        response.announce();
        setFloor(response.data.floor);
        // A waiter seating them shows in the kitchen's state, so it is fetched along with the floor
        await refreshServiceState();
        if (tableUuid !== null) await advanceUntilSeated(tableUuid);
    } catch {
        // The error has already been shown to the user
    }
}

/** Asks which customers of the group of a seated customer leave their table, with the whole group ticked */
function askWhoLeaves(uuid: string): void {
    const customer = floor.customers.find((candidate) => candidate.uuid === uuid);
    if (customer === undefined) return;

    const table = floor.tables.find((candidate) => candidate.uuid === customer.table_uuid);
    const group = getGroup(customer);
    openLeavingModal(table?.name ?? 'the table', group, async (uuids) => {
        for (const leaver of uuids) await seatCustomer(leaver, null, null, false);
    });
}

/** Gets the customers seated in the same group at the same table as a customer */
function getGroup(customer: Customer): Customer[] {
    return floor.customers.filter((member) => member.table_uuid === customer.table_uuid && member.group === customer.group);
}

/** The customers who were ready to leave when the owner was asked about their group, so a refresh doesn't ask again */
const askedLeaving = new Set<string>();

/**
 * Asks whoever runs the service who of a group leaves, once customers of it are done with their visit. Players are
 * never asked, and neither is anyone while another modal is open
 */
function offerLeaving(): void {
    if (isPlayer() || document.querySelector('.modal:not(.hidden)') !== null) return;

    const ready = floor.customers.find((customer) => customer.visit?.stage === 'leaving' && customer.table_uuid !== null && !askedLeaving.has(customer.uuid));
    if (ready === undefined) return;

    const table = floor.tables.find((candidate) => candidate.uuid === ready.table_uuid);
    const group = getGroup(ready);
    for (const member of group) askedLeaving.add(member.uuid);
    openLeavingModal(table?.name ?? 'the table', group, (uuids) => sendOffGroup(ready.uuid, uuids), () => sendOffGroup(ready.uuid, []));
}

/** Sends off the picked customers of a group, while the rest of those ready to leave stay seated */
async function sendOffGroup(uuid: string, uuids: string[]): Promise<void> {
    const formData = new FormData();
    for (const leaver of uuids) formData.append('uuids[]', leaver);

    try {
        const response = await postOnce(`${apiUrl}/customer/${uuid}/leave`, formData);
        if (!response?.ok) return;

        setFloor(response.data.floor);
        await refreshServiceState();
    } catch {
        // The error has already been shown to the user
    }
}

/** Picks a seated customer to dismiss, or takes them off the pick again */
function togglePicked(uuid: string): void {
    if (!picked.delete(uuid)) picked.add(uuid);
    renderFloor();
    renderDismissal();
}

/** Shows how many customers are picked, once any are, and forgets the ones that were seated no more */
function renderDismissal(): void {
    for (const uuid of picked) {
        if (!floor.customers.some((customer) => customer.uuid === uuid && customer.table_uuid !== null)) picked.delete(uuid);
    }

    document.getElementById('service-dismiss')!.classList.toggle('hidden', picked.size === 0);
    document.getElementById('service-dismiss-count')!.textContent = `${pluralize(picked.size, 'customer', 'customers')} picked`;
}

/** Puts the picked customers back, so nobody is picked */
function clearDismissal(): void {
    picked.clear();
    renderFloor();
    renderDismissal();
}

/** Asks whether to dismiss the picked customers, who leave unsatisfied */
function openDismissal(): void {
    document.getElementById('dismiss-modal-title')!.textContent = `Dismiss ${pluralize(picked.size, 'customer', 'customers')}`;
    openModal('dismiss-modal');
}

/** Dismisses the picked customers, who leave unsatisfied */
async function dismissCustomers(): Promise<void> {
    closeModal('dismiss-modal');
    const formData = new FormData();
    for (const uuid of picked) formData.append('uuids[]', uuid);

    try {
        const response = await postOnce(`${apiUrl}/customer/dismiss`, formData);
        if (!response?.ok) return;

        picked.clear();
        setFloor(response.data.floor);
        await refreshServiceState();
    } catch {
        // The error has already been shown to the user
    }
}

/**
 * Asks when a group leaves and whether they stay on, and saves it for the whole group. Customers made by hand have no
 * visit to begin with, and can only be given a time to leave
 */
function editVisit(group: Customer[]): void {
    const customer = group.find((member) => member.visit) ?? group[0];
    const table = floor.tables.find((candidate) => candidate.uuid === customer.table_uuid);
    openVisitModal(table?.name ?? 'the table', customer.visit?.ends_at ?? '', customer.visit !== null && customer.visit !== undefined, async (endsAt, extend) => {
        const formData = new FormData();
        formData.append('ends_at', endsAt);
        formData.append('extends', extend);

        try {
            const response = await postOnce(`${apiUrl}/customer/${customer.uuid}/visit`, formData);
            if (!response?.ok) return;

            response.announce();
            setFloor(response.data.floor);
            await refreshServiceState();
        } catch {
            // The error has already been shown to the user
        }
    });
}

/** The most minutes the clock is moved forward by itself while customers are being seated */
const MAX_SEATING_MINUTES = 30;

/**
 * Moves the clock forward a minute at a time until everyone who was sent to a seat has sat down and the waiter has
 * taken the order of their table, so the one running the service doesn't have to wait it out. It stops when someone is
 * left at the entrance who hasn't been sent to a seat yet, as they may still want to seat them first
 * @param tableUuid The table they were seated at, whose order is waited for even when they sat down straight away
 */
async function advanceUntilSeated(tableUuid: string): Promise<void> {
    if (isPlayer()) return;

    // The tables customers were sent to, whose orders are waited for once everyone is seated
    const tables = new Set<string>([tableUuid]);
    for (let minutes = 0; minutes < MAX_SEATING_MINUTES; minutes++) {
        for (const customer of floor.customers) {
            if (customer.seating !== null) tables.add(customer.seating.table_uuid);
        }
        if (floor.customers.some((customer) => customer.at_entrance && customer.seating === null)) return;

        const seating = floor.customers.some((customer) => customer.seating !== null);
        const taking = getServiceState()?.waiting.some((job) => tables.has(job.table_uuid) && job.order_uuid !== null && !job.billing && job.served_meal_uuid === null) ?? false;
        if (!seating && !taking) return;

        if (!await postParameters('/time', {advance: '1'}, false, true)) return;
        setFloor((await getData(apiUrl)).data);
    }
}

/** Seats a party waiting at the entrance on free seats of a table, all in one go */
async function seatParty(uuid: string, tableUuid: string, groups: Record<string, number>): Promise<void> {
    const formData = new FormData();
    formData.append('table_uuid', tableUuid);
    for (const [customer, group] of Object.entries(groups)) formData.append(`groups[${customer}]`, String(group));

    try {
        const response = await postOnce(`${apiUrl}/guestgroup/${uuid}/seat`, formData);
        if (!response?.ok) return;

        response.announce();
        setFloor(response.data.floor);
        // A waiter seating them shows in the kitchen's state, so it is fetched along with the floor
        await refreshServiceState();
        await advanceUntilSeated(tableUuid);
    } catch {
        // The error has already been shown to the user
    }
}

//| Customers

function openCreateCustomerModal(): void {
    (document.getElementById('customer-create-form') as HTMLFormElement).reset();
    openModal('customer-create-modal');
}

async function createCustomer(): Promise<void> {
    const form = document.getElementById('customer-create-form') as HTMLFormElement;
    if (!form.reportValidity()) return;

    const response = await submitForm(form, `${apiUrl}/customer/create`);
    if (response === null) return;

    closeModal('customer-create-modal');
    setFloor(response.floor);
}

/** Reveals a customer's real name to the players, or hides it again behind their hidden name */
async function setRevealed(uuid: string, revealed: boolean): Promise<void> {
    const formData = new FormData();
    formData.append('revealed', revealed ? '1' : '0');

    try {
        const response = await postOnce(`${apiUrl}/customer/${uuid}/edit`, formData);
        if (response?.ok) {
            response.announce();
            setFloor(response.data.floor);
        }
    } catch {
        // The error has already been shown to the user
    }
}

/** Opens the modal where a player writes the description of a customer */
function openDescriptionModal(customer: Customer): void {
    describing = customer.uuid;
    document.getElementById('customer-description-title')!.textContent = `Describe ${customer.name}`;
    (document.getElementById('customer-description') as HTMLTextAreaElement).value = customer.description ?? '';
    openModal('customer-description-modal');
}

/** Saves the description of the customer the modal was opened for */
async function saveDescription(): Promise<void> {
    if (describing === null) return;

    const formData = new FormData();
    formData.append('description', (document.getElementById('customer-description') as HTMLTextAreaElement).value);

    try {
        const response = await postOnce(`${apiUrl}/customer/${describing}/describe`, formData);
        if (response?.ok) {
            response.announce();
            closeModal('customer-description-modal');
            setFloor(response.data.floor);
        }
    } catch {
        // The error has already been shown to the user
    }
}

//| Helpers

/** What players know a customer as until their name is revealed */
function describeHiddenName(customer: Customer): string {
    return customer.hidden_name || 'Stranger';
}

/** Whether anyone is seated at a table, or on their way to it */
function isOccupied(table: Table): boolean {
    return floor.customers.some((customer) => customer.table_uuid === table.uuid || customer.seating?.table_uuid === table.uuid);
}

function toGuest(customer: Customer): Guest {
    return {uuid: customer.uuid, name: customer.name};
}

/** The guests at a table with their groups, including those a waiter is still bringing over */
function getPresentGuests(table: Table): SeatedGuest[] {
    return floor.customers
        .filter((customer) => customer.table_uuid === table.uuid || customer.seating?.table_uuid === table.uuid)
        .map((customer) => ({...toGuest(customer), group: customer.group ?? customer.seating?.group ?? 1}));
}

function getCustomer(uuid: string): Customer | null {
    return floor.customers.find((customer) => customer.uuid === uuid) ?? null;
}

/** Describes a customer for their tooltip: who they are, and their visit, which players only get to know of when ending soon */
function describeCustomerDetails(customer: Customer): TooltipContent {
    const plan = isPlayer() ? (customer.leaving_soon ? 'Leaving soon' : null) : describeVisit(customer);

    // Customers from the guestlist are temporary, so the rest were added by hand
    const rows: [string, string][] = !isPlayer() && !customer.temporary ? [['Type', 'Manual customer']] : [];
    if (plan !== null) rows.push(['Visit', plan]);
    const history = customer.history;
    if (history !== null && (history.visits > 0 || history.dismissals > 0)) {
        rows.push(['Visits', String(history.visits)]);
        if (history.satisfaction !== null) rows.push(['Average satisfaction', formatSatisfaction(history.satisfaction)]);
        rows.push(['Tips', formatMoney(history.tips)]);
        if (history.dismissals > 0) rows.push(['Dismissed', `${history.dismissals}x`]);
    }

    return {
        title: customer.name,
        rows,
        lines: customer.description ? [{text: customer.description, detail: null}] : [],
    };
}

/** Describes how long a customer plans to stay, and whether they stay on to order again and when */
function describeVisit(customer: Customer): string | null {
    const visit = customer.visit;
    if (!visit) return null;

    switch (visit.stage) {
        case 'eating':
            return visit.served ? `Eating, stays until ${visit.ends_at} and decides on re-ordering` : `Waiting for meal, stays until ${visit.ends_at}`;
        case 'ordering':
            return visit.meal === 'lunch' ? `Extended for lunch at ${visit.at} until ${visit.ends_at}` : `Re-orders at ${visit.at}, stays until ${visit.ends_at}`;
        case 'bill':
            return 'Waiting for the bill';
        default:
            return `Asks for the bill at ${visit.ends_at}, no extensions`;
    }
}

function describeLocation(customer: Customer): string {
    if (customer.table_uuid !== null) {
        const table = floor.tables.find((table) => table.uuid === customer.table_uuid);
        return `Seated at ${table?.name ?? 'a table'}, seat ${customer.seat}`;
    }

    if (customer.seating !== null) {
        const table = floor.tables.find((table) => table.uuid === customer.seating!.table_uuid);
        return `On the way to ${table?.name ?? 'a table'}`;
    }

    return customer.at_entrance ? 'At the entrance' : 'Not here';
}

(<any>window).init                    = init;
(<any>window).renderSidebar           = renderSidebar;
(<any>window).switchTab               = switchTab;
(<any>window).toggleSidebar           = toggleSidebar;
(<any>window).openCreateCustomerModal = openCreateCustomerModal;
(<any>window).createCustomer          = createCustomer;
(<any>window).openModal               = openModal;
(<any>window).closeModal              = closeModal;
(<any>window).confirmGrouping          = confirmGrouping;
(<any>window).confirmLeaving           = confirmLeaving;
(<any>window).stayLeaving              = stayLeaving;
(<any>window).confirmVisit             = confirmVisit;
(<any>window).saveDescription          = saveDescription;
(<any>window).openDismissal              = openDismissal;
(<any>window).dismissCustomers         = dismissCustomers;
(<any>window).clearDismissal           = clearDismissal;
