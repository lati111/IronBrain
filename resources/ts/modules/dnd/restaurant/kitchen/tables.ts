import {formatMoney, setField, setupDropTarget} from "../shared";
import {OrderTable} from "../orders";
import {formatShare} from "./breakdown";
import {EMPLOYEE_MIME, getDraggedEmployee, getDraggedFrom, getDraggedPlate, PLATE_MIME, STACK_MIME} from "./drag";
import {createSpan, formatMinutes} from "./elements";
import {onRightClick} from "./menu";
import {describeOrder} from "./order-details";
import {getOrderStatus, getRoundOrders} from "./order-status";
import {acceptsStack, serveStack} from "./plates";
import {openPrioritizeMenu} from "./prioritize";
import {createDraggableEmployeeIcon} from "./staff";
import {canControl, getServiceState, isPlayer, mayWait, postParameters} from "./state";
import {setTooltip, TooltipContent} from "./tooltip";
import {Employee, Order} from "./types";

/** What a table on the floor shows of the service: its waiter, the waiter's jobs, and how its orders are coming along */

/**
 * Fills a table's element with its waiter, orders and cleaning, and lets it take plates, waiters and cleaners dropped on it
 * @param element The table's element
 * @param table The table
 * @param occupied Whether customers are seated at the table
 */
export function renderTableService(element: HTMLElement, table: OrderTable & {clean_bonus: number | null}, occupied: boolean): void {
    const orders = getTableOrders(table);
    renderOrders(element, orders);
    renderWaiter(element, table);
    renderWaiterJob(element, table);
    renderCleaning(element, table);

    // A plated portion can be brought to the table when it is still waiting for one of that recipe
    setupDropTarget(element, PLATE_MIME, (uuid) => {
        postParameters(`/plate/${uuid}/deliver`, {table_uuid: table.uuid});
    }, () => {
        // Only items without a plate on its way yet, and only when someone waits the table to bring it. Players bring
        // plates to the tables their employees wait
        const plate = getDraggedPlate();
        return mayWait(table.uuid) && plate !== null && getWaiter(table) !== null && orders.some((order) => order.status === 'open'
            && order.items.some((item) => !item.served && !item.on_the_way && item.recipe_uuid === plate.recipe_uuid));
    });

    // A stack of plates dropped on the table brings all of it, or asks which plates when it is more than the table wants
    setupDropTarget(element, STACK_MIME, () => serveStack(table.uuid, orders),
        () => mayWait(table.uuid) && getWaiter(table) !== null && acceptsStack(orders));

    // An employee dropped on the table waits it, taking its orders. Players can't take a table from someone else's waiter
    setupDropTarget(element, EMPLOYEE_MIME, (uuid) => assignWaiter(table, uuid), () => {
        const employee = getDraggedEmployee();
        const waiter = getWaiter(table);
        return employee !== null && getDraggedFrom() !== 'table_cleaning' && !employee.tables.includes(table.uuid)
            && (waiter === null || canControl(waiter));
    });

    // The duplicate icon of an employee cleaning tables, dropped on a table without customers, queues it to be cleaned
    setupDropTarget(element, EMPLOYEE_MIME, (uuid) => {
        postParameters(`/table/${table.uuid}/clean`, {employee_uuid: uuid}, false);
    }, () => getDraggedFrom() === 'table_cleaning' && !occupied && getDraggedEmployee() !== null);
}

//| Cleaning

/** Shows whether the table is clean, or who is cleaning it and how long until they are done */
function renderCleaning(element: HTMLElement, table: OrderTable & {clean_bonus: number | null}): void {
    const badge = element.querySelector('[data-clean]') as HTMLElement;
    badge.classList.toggle('hidden', table.clean_bonus === null);
    if (table.clean_bonus !== null) badge.title = `Clean: adds ${formatShare(table.clean_bonus)} satisfaction to the next group seated`;

    const container = element.querySelector('[data-clean-job]') as HTMLElement;
    const jobs = (getServiceState()?.table_cleaning ?? []).filter((job) => job.table_uuid === table.uuid);
    container.classList.toggle('hidden', jobs.length === 0);
    if (jobs.length === 0) return;

    const job = jobs[0];
    const cleaner = getServiceState()!.employees.find((employee) => employee.uuid === job.employee_uuid);
    const time = job.minutes_left !== null ? formatMinutes(job.minutes_left) : 'no cleaner';
    setField(container, 'job', `${cleaner?.name ?? 'Cleaning'} cleans · ${time}`);
    (container.querySelector('[data-clean-job-fill]') as HTMLElement).style.width = `${Math.round(job.progress * 100)}%`;
}

//| Waiters

/** The employee waiting a table, who takes its orders */
export function getWaiter(table: OrderTable): Employee | null {
    return getServiceState()?.employees.find((employee) => employee.tables.includes(table.uuid)) ?? null;
}

/** Shows who waits the table, whose icon can be dragged to another table or back to the staff */
function renderWaiter(element: HTMLElement, table: OrderTable): void {
    const slot = element.querySelector('[data-waiter]') as HTMLElement;
    slot.replaceChildren();

    const waiter = getWaiter(table);
    if (waiter !== null) {
        slot.appendChild(createDraggableEmployeeIcon(waiter));
    }
}

/** Shows the job the waiter is on at the table, with its progress and how long it takes until it is done */
function renderWaiterJob(element: HTMLElement, table: OrderTable): void {
    const container = element.querySelector('[data-waiter-job]') as HTMLElement;
    const jobs = (getServiceState()?.waiting ?? []).filter((job) => job.table_uuid === table.uuid);
    container.classList.toggle('hidden', jobs.length === 0);
    if (jobs.length === 0) return;

    // Jobs are named without their table, such as "Taking an order" rather than "Taking an order at Booth"
    const describeJob = (task: string) => task.replace(/ (at|to) .*$/, '');

    const job = jobs[0];
    const more = jobs.length > 1 ? ` (+${jobs.length - 1})` : '';
    const time = job.minutes_left !== null ? formatMinutes(job.minutes_left) : 'no waiter';
    setField(container, 'job', `${describeJob(job.task)}${more} · ${time}`);
    container.title = jobs.map((candidate) => candidate.task).join('\n');
    (container.querySelector('[data-waiter-job-fill]') as HTMLElement).style.width = `${Math.round(job.progress * 100)}%`;

    // Any of the table's jobs can be moved to the front of its waiter's queue, by whoever runs the floor
    if (isPlayer()) return;
    onRightClick(container, () => openPrioritizeMenu(container, `${table.name}: waiter`,
        jobs.map((candidate) => candidate.uuid),
        jobs.length > 1 ? jobs.map((candidate) => describeJob(candidate.task).toLowerCase()) : []));
}

export async function assignWaiter(table: OrderTable, employeeUuid: string | null): Promise<void> {
    await postParameters(`/table/${table.uuid}/waiter`, employeeUuid !== null ? {employee_uuid: employeeUuid} : {}, false);
}

//| Orders

export function getTableOrders(table: OrderTable): Order[] {
    return (getServiceState()?.orders ?? []).filter((order) => order.table_uuid === table.uuid);
}

/** Shows each round of the table's orders on a row of its own, with its status, how long ago and how far along it is */
function renderOrders(element: HTMLElement, orders: Order[]): void {
    const container = element.querySelector('[data-orders]') as HTMLElement;
    const groups = [...new Set(orders.map((order) => order.group))].sort((a, b) => a - b);
    // A group that orders again stops relaxing, so the rounds it ate are no longer shown
    const shown = groups.flatMap((group) => {
        const rounds = orders.filter((order) => order.group === group).flatMap(getRoundOrders);
        return rounds.filter((round, index) => !round.eaten || index === rounds.length - 1);
    });
    container.replaceChildren(...shown.map(createOrderRow));
}

/** Creates the row of an order, led by its group: its coloured status and description, with a bar below that fills as the status goes on */
function createOrderRow(order: Order): HTMLElement {
    const job = (getServiceState()?.waiting ?? []).find((candidate) => candidate.order_uuid === order.uuid && !candidate.billing && candidate.served_meal_uuid === null);
    const status = getOrderStatus(order, job?.progress ?? 0);

    const row = document.createElement('div');
    row.className = `service-table-order order-${status.tone}`;
    setTooltip(row, describeGroupDetails(order));

    row.append(createSpan(`[${order.group}]`, 'service-table-order-group'));
    row.append(createSpan(status.label, 'service-table-order-status'));
    if (status.text !== null) row.append(createSpan(` · ${status.text}`, ''));
    if (status.progress === null) return row;

    const bar = document.createElement('div');
    bar.className = `service-table-progress-bar order-bar-${status.barTone}`;
    const fill = document.createElement('div');
    fill.style.width = `${Math.round(status.progress * 100)}%`;
    bar.appendChild(fill);
    row.appendChild(bar);
    return row;
}

/** Describes a group's round for its tooltip: how far along it is, what it waits on, what it spent so far and what the service adds to its satisfaction */
function describeGroupDetails(order: Order): TooltipContent {
    const rows: [string, string][] = [['Status', describeOrder(order)]];

    const waiting = new Map<string, number>();
    for (const item of order.items.filter((candidate) => !candidate.served)) {
        waiting.set(item.name, (waiting.get(item.name) ?? 0) + 1);
    }
    if (waiting.size > 0) {
        rows.push(['Waiting on', [...waiting].map(([name, amount]) => amount > 1 ? `${name} ×${amount}` : name).join(', ')]);
    }

    // The round only has its own items, while the group spent on every round
    const spent = (getServiceState()?.orders.find((candidate) => candidate.uuid === order.uuid) ?? order).items
        .filter((item) => item.served)
        .reduce((total, item) => total + item.price, 0);
    rows.push(['Spent so far', formatMoney(spent)]);
    rows.push(['Satisfaction', `${formatShare(order.service_satisfaction)} from the service`]);

    return {title: `Group ${order.group}`, rows, lines: []};
}
