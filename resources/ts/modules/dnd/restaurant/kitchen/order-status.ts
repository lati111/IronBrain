import {formatMinutes} from "./elements";
import {getServiceState} from "./state";
import {Order} from "./types";

/** How an order is coming along as the floor shows it: a coloured status, a short description and a bar */

/** The colour of a status, which an order's row and the ring of its customers share */
export type StatusTone = 'yellow' | 'orange' | 'red' | 'blue' | 'green';

export interface OrderStatus {
    /** Such as "Waiting for order" */
    label: string;
    /** Such as "ordered 4m ago", or null when there is nothing to add to the label */
    text: string | null;
    tone: StatusTone;
    /** How far along the bar is, from 0 to 1, or null when there is no bar */
    progress: number | null;
    /** The colour of the bar, which is yellow while eating whatever the status */
    barTone: StatusTone;
}

/** How much longer than expected a table waits before the wait turns red, as a share of the expected wait */
const OVERDUE_SHARE = 0.5;

/** Gets the colour of a wait: yellow until the expected wait has elapsed, orange after, and red once it is 50% over */
export function getWaitTone(elapsed: number, expected: number): StatusTone {
    if (elapsed >= expected * (1 + OVERDUE_SHARE)) return 'red';

    return elapsed >= expected ? 'orange' : 'yellow';
}

/**
 * Describes where an order is at: waiting to be taken, waiting for its food, eating it or relaxing afterwards
 * @param order The order
 * @param taking How far along the waiter is taking the order, from 0 to 1, while they are
 */
export function getOrderStatus(order: Order, taking: number): OrderStatus {
    const wait = getWaitTone(order.ordered_minutes_ago, order.wait_offset);
    const items = order.items;

    if (order.status === 'taking') {
        return {label: 'Waiting to order', text: `requested ${formatMinutes(order.ordered_minutes_ago)} ago`, tone: wait, progress: taking, barTone: wait};
    }
    if (order.status === 'taken' || order.status === 'open') {
        return {label: 'Waiting for order', text: `ordered ${formatMinutes(order.ordered_minutes_ago)} ago`, tone: wait, progress: null, barTone: wait};
    }

    if (order.bill_requested) {
        return {label: order.bill_taken ? 'Bill taken' : 'Waiting for bill', text: null, tone: order.bill_taken ? 'green' : 'orange', progress: null, barTone: 'orange'};
    }

    const served = `served ${formatMinutes(order.fulfilled_minutes_ago ?? 0)} ago`;
    if (order.eaten) {
        return {label: 'Relaxing', text: null, tone: 'blue', progress: null, barTone: 'blue'};
    }

    const eaten = items.reduce((total, item) => total + (item.consumed ? 1 : item.eaten), 0);
    return {label: 'Eating', text: served, tone: 'blue', progress: items.length === 0 ? 0 : eaten / items.length, barTone: 'yellow'};
}

/** Splits an order into its rounds, each as the order was while it was on that round */
export function getRoundOrders(order: Order): Order[] {
    return order.rounds.map((round) => ({
        ...order,
        status: round.status,
        ordered_minutes_ago: round.ordered_minutes_ago,
        fulfilled_minutes_ago: round.fulfilled_minutes_ago,
        wait_offset: round.wait_offset,
        eaten: round.eaten,
        items: order.items.filter((item) => item.round === round.round),
    }));
}

/**
 * Gets the status colour of the round a seated customer is a part of. That is the latest round of their group they have
 * a portion in, or one still being taken, which covers the whole group
 * @param customerUuid The customer
 * @param tableUuid The table they are seated at
 * @param group The group they are in at the table
 */
export function getCustomerTone(customerUuid: string, tableUuid: string, group: number | null): StatusTone | null {
    const rounds = (getServiceState()?.orders ?? []).filter((order) => order.table_uuid === tableUuid && order.group === group)
        .flatMap(getRoundOrders)
        .filter((round) => round.items.length === 0 || round.items.some((item) => item.customer_uuid === customerUuid));
    const round = rounds[rounds.length - 1];
    if (round === undefined) return null;

    return getOrderStatus(round, 0).tone;
}
