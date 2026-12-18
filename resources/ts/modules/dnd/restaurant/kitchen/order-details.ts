import {openModal, closeModal} from "../../../../components/modal";
import {formatMoney, formatSatisfaction, refreshMoneyInputs, setupMoneyInput} from "../shared";
import {openOrderModal, OrderTable, SeatedCustomer} from "../orders";
import {describeQualityStages, describeServiceStages, formatShare} from "./breakdown";
import {createSpan, createTextElement, formatMinutes} from "./elements";
import {getServiceState, isPlayer, mayWait, post} from "./state";
import {Bill, BillItem, Order} from "./types";

/**
 * Looking after an order once it is placed: its portions being eaten, a tip or discount, and editing, finishing or
 * cancelling it
 */

/** The order open in the details modal, along with its table and who sits there, for editing it from there */
let details: {order: Order, table: OrderTable, customers: SeatedCustomer[]} | null = null;
let moneyInputsReady = false;

//| Order details

/**
 * Opens the details of an order, from where its portions are marked as eaten, a tip or discount is given, and the
 * order is edited, finished or cancelled
 * @param order The order
 * @param table The table it was placed at
 * @param customers The customers seated at the table, for editing the order
 */
export function openOrderDetails(order: Order, table: OrderTable, customers: SeatedCustomer[]): void {
    details = {order, table, customers};
    setupDetailMoneyInputs();

    (document.getElementById('order-tip') as HTMLInputElement).value = String(order.tip);
    (document.getElementById('order-discount') as HTMLInputElement).value = String(order.discount);
    refreshMoneyInputs(document.getElementById('order-details-modal')!);

    renderOrderDetails();
    openModal('order-details-modal');
}

/** Fills the details modal with the order as it currently is */
function renderOrderDetails(): void {
    if (details === null) return;
    const {order, table} = details;

    document.getElementById('order-details-title')!.textContent = `${table.name}, ordered at ${order.ordered_at}`;
    const status = describeOrder(order);
    setOrderRating('order-details-status', order.satisfaction !== null ? `${status} ·` : status, order.satisfaction, describeSatisfaction(order));

    const list = document.getElementById('order-details-items') as HTMLElement;
    list.replaceChildren();
    let round = 0;
    for (const item of order.items) {
        // Each round of an order that was ordered again is listed under its own heading
        if (order.round > 1 && item.round !== round) {
            round = item.round;
            list.appendChild(createTextElement('li', 'order-details-round text-xs uppercase text-gray-500', `Round ${round}`));
        }

        const row = document.createElement('li');
        row.className = 'order-details-item';
        row.classList.toggle('served', item.served);
        row.classList.toggle('consumed', item.consumed);

        const actions = document.createElement('span');
        actions.className = 'w-20 text-right';
        if (item.served && !item.consumed && !isPlayer()) {
            const consume = createTextElement('button', 'interactive text-xs', 'Consumed');
            consume.addEventListener('click', () => orderAction(`/item/${item.uuid}/consume`));
            actions.appendChild(consume);
        }

        const eating = item.served && !item.consumed && item.eaten > 0 ? ` (${Math.round(item.eaten * 100)}% eaten)` : '';
        const dismissed = item.dismissed ? ' (dismissed)' : '';
        const name = item.served ? `✓ ${item.name}${eating}${dismissed}` : item.on_the_way ? `${item.name} (on its way)` : item.name;
        const satisfaction = createSpan(item.meal_satisfaction !== null ? formatSatisfaction(item.meal_satisfaction) : '', 'order-satisfaction w-10 text-right');
        satisfaction.title = 'How much the meal was liked, without the service';
        row.title = describeQualityStages(item.quality_stages ?? {}).join('\n');
        row.append(
            createSpan(name, 'flex-1 truncate'),
            satisfaction,
            createSpan(item.customer_name ?? 'Table', 'text-gray-500'),
            createSpan(formatMoney(item.price), 'min-w-16 text-right whitespace-nowrap'),
            actions,
        );
        list.appendChild(row);
    }

    document.getElementById('order-details-subtotal')!.textContent = formatMoney(order.total_price);
    document.getElementById('order-details-total')!.textContent = formatMoney(order.payable);

    const uneaten = order.items.some((item) => item.served && !item.consumed);
    document.getElementById('order-consume')!.classList.toggle('hidden', !uneaten || isPlayer());
    const settled = order.status === 'open' || order.status === 'fulfilled';
    document.getElementById('order-reorder')!.classList.toggle('hidden', !settled || order.table_uuid === null || !mayWait(order.table_uuid));
    document.getElementById('order-request-bill')!.classList.toggle('hidden', order.bill_requested || isPlayer());
    document.getElementById('order-settle-bill')!.classList.toggle('hidden', !order.bill_taken || order.table_uuid === null || !mayWait(order.table_uuid));
    // Players note down the orders of their tables once they are taken, but can't change them after. The orders of other
    // tables are only looked at
    const taken = order.status === 'taken';
    const mayEdit = !isPlayer() || (taken && order.table_uuid !== null && mayWait(order.table_uuid));
    document.getElementById('order-edit')!.classList.toggle('hidden', !mayEdit);
    document.getElementById('order-edit')!.textContent = taken ? 'Note down' : 'Edit';
}

/** Describes how far along an order is, with how long ago it was placed or fully served */
export function describeOrder(order: Order): string {
    if (order.status === 'taking') {
        return `Being taken for ${formatMinutes(order.ordered_minutes_ago)}`;
    }
    if (order.status === 'taken') {
        return 'Taken, waiting to be noted down';
    }

    const served = order.items.filter((item) => item.served).length;
    if (order.eaten) {
        return 'Idle';
    }
    if (order.status === 'fulfilled') {
        return `All ${order.items.length} served ${formatMinutes(order.fulfilled_minutes_ago ?? 0)} ago`;
    }

    return `${served}/${order.items.length} served, ordered ${formatMinutes(order.ordered_minutes_ago)} ago`;
}

/** The tip and discount fields show coins while not being edited, set up the first time the details open */
function setupDetailMoneyInputs(): void {
    if (moneyInputsReady) return;
    moneyInputsReady = true;

    for (const id of ['order-tip', 'order-discount']) {
        const input = document.getElementById(id) as HTMLInputElement;
        setupMoneyInput(input);
        input.addEventListener('change', saveTipAndDiscount);
    }
}

async function saveTipAndDiscount(): Promise<void> {
    if (details === null) return;

    const tip = document.getElementById('order-tip') as HTMLInputElement;
    const discount = document.getElementById('order-discount') as HTMLInputElement;
    if (!tip.reportValidity() || !discount.reportValidity()) return;

    const formData = new FormData();
    formData.append('tip', tip.value === '' ? '0' : tip.value);
    formData.append('discount', discount.value === '' ? '0' : discount.value);
    await orderAction('/adjust', formData, false);
}

function editOrder(): void {
    if (details === null) return;

    const {order, table, customers} = details;
    closeModal('order-details-modal');
    openOrderModal(table, customers, order);
}

function consumeOrder(): void {
    orderAction('/consume');
}

/** Has the table order again, adding a round to the order for the waiter to take */
async function reorder(): Promise<void> {
    if (!await orderAction('/reorder')) return;

    closeModal('order-details-modal');
}

/** Notes that the table asked for the bill, from when the wait until it is settled counts against the service */
function requestBill(): void {
    orderAction('/bill');
}

async function finishOrder(): Promise<void> {
    await finish('/finish');
}

/** Accepts the bill the waiter took, which finishes the order and has its customers leave */
async function settleBill(): Promise<void> {
    await finish('/settle-bill');
}

/** Finishes the order through an endpoint, then shows its bill */
async function finish(path: string): Promise<void> {
    if (!await orderAction(path)) return;

    const bill = getServiceState()?.bill;
    if (bill !== undefined) openBill(bill);
}

/** Describes what the satisfaction of a table is made up of: the meals and what each step of the service added */
function describeSatisfaction(order: Order): string {
    return [
        `Meals ${formatSatisfaction(order.meal_satisfaction)}`,
        ...describeServiceStages(order.service_stages).map((line) => `  ${line}`),
        `Service ${formatShare(order.service_satisfaction)} satisfaction`,
    ].join('\n');
}

/** Shows a line about an order, followed by how satisfied the whole table is when it has been rated */
function setOrderRating(id: string, text: string, satisfaction: number | null, breakdown?: string): void {
    const element = document.getElementById(id) as HTMLElement;
    element.textContent = text;
    if (satisfaction === null) return;

    const total = createSpan(formatSatisfaction(satisfaction), 'order-satisfaction-total');
    if (breakdown !== undefined) total.title = breakdown;
    element.append(' ', total);
}

//| Bill

/** Shows the bill of a finished order: how satisfied the table was, what each stage added, and what was earned */
export function openBill(bill: Bill): void {
    document.getElementById('order-bill-title')!.textContent = bill.table_name !== null ? `Bill for ${bill.table_name}` : 'Bill';
    setOrderRating('order-bill-satisfaction', bill.satisfaction !== null ? 'Satisfaction' : 'Nothing was served', bill.satisfaction);

    const items = document.getElementById('order-bill-items') as HTMLElement;
    items.replaceChildren(...bill.items.map(createBillItem));

    // Meal satisfaction is the quality divided by 5 and service satisfaction the service quality divided by 2, added
    // together for each portion
    const service = document.getElementById('order-bill-service') as HTMLElement;
    service.replaceChildren(
        ...describeServiceStages(bill.service_stages).map((line) => createTextElement('li', 'order-details-item', line)),
        createBillRow(`Service quality ${formatShare(bill.service_quality)}`, `${formatShare(bill.service_satisfaction)} satisfaction`),
    );

    document.getElementById('order-bill-food')!.textContent = formatMoney(bill.food);
    document.getElementById('order-bill-tip')!.textContent = bill.customer_tip !== bill.tip
        ? `${formatMoney(bill.tip)} (${formatMoney(bill.customer_tip)} from the customers)`
        : formatMoney(bill.tip);
    document.getElementById('order-bill-total')!.textContent = formatMoney(bill.payable);
    openModal('order-bill-modal');
}

/** A portion on the bill, with what it earned, how it was liked, and what each stage added to its quality */
function createBillItem(item: BillItem): HTMLElement {
    const row = document.createElement('li');
    row.className = 'order-details-item flex-wrap';

    const liked = item.meal_satisfaction !== null
        ? `Q${item.quality} · ${formatSatisfaction(item.satisfaction)}`
        : 'Not served';
    const rating = createSpan(item.dismissed ? `${liked} · dismissed` : liked, 'order-satisfaction');
    if (item.dismissed) rating.classList.add('text-red-600');
    if (item.meal_satisfaction !== null) {
        rating.title = `Q${item.quality} is the quality it was served at, which makes the meal worth ${item.meal_satisfaction} satisfaction. `
            + 'The stars add the service to that';
    }
    row.append(
        createSpan(item.name, 'flex-1 truncate'),
        createSpan(item.customer_name ?? 'Table', 'text-gray-500'),
        rating,
        createSpan(formatMoney(item.price), 'min-w-16 text-right whitespace-nowrap'),
    );

    const stages = describeQualityStages(item.quality_stages ?? {});
    if (stages.length > 0) {
        row.appendChild(createSpan(stages.join(', '), 'w-full text-xs text-gray-500'));
    }

    return row;
}

function createBillRow(label: string, value: string): HTMLElement {
    const row = document.createElement('li');
    row.className = 'order-details-item font-semibold';
    row.append(createSpan(label, 'flex-1'), createSpan(value, 'text-right'));
    return row;
}

function openCancelOrderModal(): void {
    if (details === null) return;

    closeModal('order-details-modal');
    openModal('order-cancel-modal');
}

/** Goes back to the details of the order, as cancelling it was called off */
function keepOrder(): void {
    closeModal('order-cancel-modal');
    if (details !== null) openModal('order-details-modal');
}

async function cancelOrder(): Promise<void> {
    closeModal('order-cancel-modal');
    await orderAction('/cancel');
}

/**
 * Performs an action on the order open in the details modal, then shows it as it is now, or closes the details once
 * the order is done
 * @param path The path of the action, after the order's own path
 * @param formData The parameters of the action
 * @param announce Whether to show the result as a toast
 * @returns Whether the action succeeded
 */
async function orderAction(path: string, formData: FormData = new FormData(), announce: boolean = true): Promise<boolean> {
    if (details === null) return false;

    if (!await post(`/order/${details.order.uuid}${path}`, formData, announce)) return false;

    const order = getServiceState()?.orders.find((candidate) => candidate.uuid === details?.order.uuid) ?? null;
    if (order === null) {
        details = null;
        closeModal('order-details-modal');
        return true;
    }

    details.order = order;
    renderOrderDetails();
    return true;
}

(<any>window).editOrder            = editOrder;
(<any>window).consumeOrder         = consumeOrder;
(<any>window).requestBill          = requestBill;
(<any>window).reorder              = reorder;
(<any>window).settleBill           = settleBill;
(<any>window).finishOrder          = finishOrder;
(<any>window).openCancelOrderModal = openCancelOrderModal;
(<any>window).keepOrder            = keepOrder;
(<any>window).cancelOrder          = cancelOrder;
