import {getData} from "../../../main";
import {openModal, init as initModals, closeModal} from "../../../components/modal";
import {formatMoney, formatSatisfaction, postOnce, refreshMoneyInputs, setField, setupMoneyInput} from "./shared";

interface Transaction {
    uuid: string;
    /** What the transaction was, such as the profit of a service or one added by hand */
    type: string;
    title: string;
    /** More about the transaction, shown when it is opened */
    description: string | null;
    /** In bits, negative when money went out */
    amount: number;
    /** In the restaurant's time, as Y-m-d H:i */
    occurred_at: string;
}

/** A day's finances: the profit of a service, broken down */
interface ServiceTransaction extends Transaction {
    /** Satisfaction is how satisfied the customers were with everything served, from 1 up */
    service: {started_at: string, ended_at: string | null, profit: number, satisfaction: number | null};
    orders: FinanceOrder[];
    customers: {name: string, portions: number, profit: number, satisfaction: number | null}[];
    recipes: {name: string, amount: number, total: number}[];
}

interface FinanceOrder {
    uuid: string;
    table: string | null;
    status: string;
    /** As H:i */
    ordered_at: string;
    items: {name: string, price: number, customer: string | null, satisfaction: number | null}[];
    total_price: number;
    discount: number;
    tip: number;
    /** What was paid for it, nothing when cancelled */
    paid: number;
    /** How satisfied the table was, or null when nothing was rated */
    satisfaction: number | null;
}

/** The transactions of one kind between two dates, such as everything the restaurant earned from its services */
interface OverviewGroup {
    type: string;
    title: string;
    count: number;
    income: number;
    expenses: number;
    net: number;
    transactions: Transaction[];
}

interface Overview {
    groups: OverviewGroup[];
    income: number;
    expenses: number;
    net: number;
}

interface SupplyOrder {
    uuid: string;
    name: string;
    /** The day of the month it is delivered on */
    day: number;
    /** In bits */
    cost: number;
    items: {ingredient_uuid: string, name: string | null, amount: number}[];
}

let apiUrl = '';
let overviewUrl = '';
let supplyUrl = '';
let isPlayer = false;
let ingredients: {uuid: string, name: string}[] = [];

//| Initialisation

async function init(): Promise<void> {
    const page = document.getElementById('finances') as HTMLElement;
    apiUrl = page.dataset.apiUrl!;
    overviewUrl = page.dataset.overviewUrl!;
    supplyUrl = page.dataset.supplyUrl!;
    isPlayer = page.dataset.player === '1';
    initModals();
    document.querySelectorAll<HTMLInputElement>('input[data-money]').forEach(setupMoneyInput);

    // The overview starts on the current month of the restaurant
    const form = document.getElementById('overview-form') as HTMLFormElement;
    (form.elements.namedItem('from') as HTMLInputElement).value = `${page.dataset.date!.slice(0, 8)}01`;
    (form.elements.namedItem('to') as HTMLInputElement).value = page.dataset.date!;

    const response = await getData(apiUrl);
    renderTransactions(response.data.transactions as Transaction[]);
    await loadOverview();
    if (!isPlayer) await loadSupplyOrders();
}

//| Transaction log

function renderTransactions(transactions: Transaction[]): void {
    const list = document.getElementById('finance-list') as HTMLElement;
    const template = document.getElementById('finance-row-template') as HTMLTemplateElement;
    list.replaceChildren();

    for (const transaction of transactions) {
        const row = template.content.firstElementChild!.cloneNode(true) as HTMLElement;
        setField(row, 'date', formatDateTime(transaction.occurred_at));
        setField(row, 'title', transaction.title);
        setAmount(row.querySelector('[data-field="amount"]') as HTMLElement, transaction.amount, true);

        row.addEventListener('click', () => openTransaction(transaction.uuid));
        row.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                openTransaction(transaction.uuid);
            }
        });

        list.appendChild(row);
    }

    if (transactions.length === 0) {
        const empty = document.createElement('li');
        empty.className = 'text-center text-gray-400 py-4 text-sm';
        empty.textContent = 'No transactions yet';
        list.appendChild(empty);
    }
}

//| Overview

/** Gathers what happened between the two dates, grouped, with each group opening to its transactions */
async function loadOverview(): Promise<void> {
    const form = document.getElementById('overview-form') as HTMLFormElement;
    if (!form.reportValidity()) return;

    const response = await getData(overviewUrl, new FormData(form));
    renderOverview(response.data as Overview);
}

function renderOverview(overview: Overview): void {
    const body = document.getElementById('overview-body') as HTMLElement;
    body.replaceChildren();

    if (overview.groups.length === 0) {
        const empty = document.createElement('p');
        empty.className = 'text-center text-gray-400 py-4 text-sm';
        empty.textContent = 'No transactions in this period';
        body.appendChild(empty);
        return;
    }

    const list = document.createElement('ul');
    list.className = 'finance-list';
    overview.groups.forEach((group) => list.appendChild(createOverviewGroup(group)));

    const total = createOverviewRow('Total', `+${formatMoney(overview.income)} / -${formatMoney(overview.expenses)}`, overview.net, 'overview-total');
    total.classList.add('font-semibold');
    list.appendChild(total);
    body.appendChild(list);
}

/** A group's row with its totals, which opens and closes the list of its transactions */
function createOverviewGroup(group: OverviewGroup): HTMLElement {
    const item = document.createElement('li');
    const row = createOverviewRow(`${group.title} (${group.count})`, `+${formatMoney(group.income)} / -${formatMoney(group.expenses)}`, group.net, 'overview-group');
    row.setAttribute('role', 'button');
    row.tabIndex = 0;
    row.dataset.type = group.type;

    const transactions = createSection('', ['Date', 'Title', 'Amount'], group.transactions.map((transaction) => ({
        cells: [formatDateTime(transaction.occurred_at), transaction.title, formatMoney(transaction.amount)],
    })), '');
    transactions.classList.add('hidden', 'px-3', 'pb-2');
    transactions.setAttribute('dusk', 'overview-transactions');

    const toggle = () => transactions.classList.toggle('hidden');
    row.addEventListener('click', toggle);
    row.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            toggle();
        }
    });

    item.append(row, transactions);
    return item;
}

function createOverviewRow(title: string, detail: string, net: number, dusk: string): HTMLElement {
    const row = document.createElement('div');
    row.className = 'finance-row';
    row.setAttribute('dusk', dusk);

    const name = document.createElement('span');
    name.className = 'flex-1 truncate';
    name.textContent = title;
    const extra = document.createElement('span');
    extra.className = 'text-sm text-gray-500';
    extra.textContent = detail;
    const amount = document.createElement('span');
    setAmount(amount, net, true);

    row.append(name, extra, amount);
    return row;
}

//| Supply orders

async function loadSupplyOrders(): Promise<void> {
    const response = await getData(supplyUrl);
    ingredients = response.data.ingredients;
    renderSupplyOrders(response.data.orders as SupplyOrder[]);
}

function renderSupplyOrders(orders: SupplyOrder[]): void {
    const list = document.getElementById('supply-list') as HTMLElement;
    const template = document.getElementById('supply-row-template') as HTMLTemplateElement;
    list.replaceChildren();

    for (const order of orders) {
        const row = template.content.firstElementChild!.cloneNode(true) as HTMLElement;
        setField(row, 'day', `Every ${order.day}${ordinal(order.day)}`);
        setField(row, 'title', order.name);
        row.querySelector<HTMLElement>('[data-field="title"]')!.title = order.items.map((item) => `${item.amount}× ${item.name ?? 'Unknown'}`).join(', ');
        setField(row, 'cost', formatMoney(order.cost));
        row.querySelector('[data-field="delete"]')!.addEventListener('click', () => deleteSupplyOrder(order.uuid));
        list.appendChild(row);
    }

    if (orders.length === 0) {
        const empty = document.createElement('li');
        empty.className = 'text-center text-gray-400 py-4 text-sm';
        empty.textContent = 'No supply orders yet';
        list.appendChild(empty);
    }
}

/** Gives the suffix of a day of the month, such as "st" for 1 */
function ordinal(day: number): string {
    if (day >= 11 && day <= 13) return 'th';
    return ['th', 'st', 'nd', 'rd'][day % 10] ?? 'th';
}

function openSupplyModal(): void {
    const form = document.getElementById('supply-form') as HTMLFormElement;
    form.reset();
    refreshMoneyInputs(form);
    document.getElementById('supply-items')!.replaceChildren();
    addSupplyItem();
    openModal('supply-modal');
    (form.elements.namedItem('name') as HTMLInputElement).focus();
}

/** Adds a row to the supply order for another ingredient */
function addSupplyItem(): void {
    const row = document.createElement('div');
    row.className = 'flex gap-2 items-center';
    row.dataset.supplyItem = '1';

    const select = document.createElement('select');
    select.className = 'underlined flex-1';
    select.required = true;
    for (const ingredient of ingredients) {
        const option = document.createElement('option');
        option.value = ingredient.uuid;
        option.textContent = ingredient.name;
        select.appendChild(option);
    }

    const amount = document.createElement('input');
    amount.type = 'number';
    amount.className = 'underlined w-24';
    amount.min = '0.01';
    amount.step = '0.01';
    amount.value = '1';
    amount.required = true;

    const remove = document.createElement('button');
    remove.type = 'button';
    remove.className = 'cancel_interactive px-2';
    remove.textContent = '✕';
    remove.addEventListener('click', () => row.remove());

    row.append(select, amount, remove);
    document.getElementById('supply-items')!.appendChild(row);
}

async function createSupplyOrder(): Promise<void> {
    const form = document.getElementById('supply-form') as HTMLFormElement;
    if (!form.reportValidity()) return;

    const fields = new FormData(form);
    const items = [...document.querySelectorAll<HTMLElement>('[data-supply-item]')].map((row) => ({
        ingredient_uuid: row.querySelector('select')!.value,
        amount: row.querySelector('input')!.value,
    }));

    try {
        const response = await postOnce(`${supplyUrl}/create`, JSON.stringify({
            name: fields.get('name'),
            day: fields.get('day'),
            cost: fields.get('cost'),
            deliver_now: fields.get('deliver_now') === '1',
            items,
        }));
        if (!response?.ok) return;
        response.announce();

        closeModal('supply-modal');
        renderSupplyOrders(response.data.orders as SupplyOrder[]);
    } catch {
        // The error has already been shown to the user
    }
}

async function deleteSupplyOrder(uuid: string): Promise<void> {
    try {
        const response = await postOnce(`${supplyUrl}/${uuid}/delete`);
        if (!response?.ok) return;
        response.announce();

        renderSupplyOrders(response.data.orders as SupplyOrder[]);
    } catch {
        // The error has already been shown to the user
    }
}

//| Details

async function openTransaction(uuid: string): Promise<void> {
    const response = await getData(`${apiUrl}/${uuid}`);
    const transaction = response.data as Transaction;

    document.getElementById('finance-modal-title')!.textContent = transaction.title;
    const meta = document.getElementById('finance-modal-meta') as HTMLElement;
    meta.textContent = `${formatDateTime(transaction.occurred_at)} · `;
    const amount = document.createElement('span');
    setAmount(amount, transaction.amount, true);
    meta.appendChild(amount);

    const description = document.getElementById('finance-modal-description') as HTMLTextAreaElement;
    description.value = transaction.description ?? '';
    description.classList.toggle('hidden', transaction.description === null);

    const body = document.getElementById('finance-modal-body') as HTMLElement;
    body.replaceChildren();
    if ('service' in transaction) {
        renderServiceDetails(body, transaction as ServiceTransaction);
    }

    openModal('finance-modal');
}

//| Adding by hand

function openTransactionModal(): void {
    const form = document.getElementById('transaction-form') as HTMLFormElement;
    form.reset();
    refreshMoneyInputs(form);
    openModal('transaction-modal');
    (form.elements.namedItem('title') as HTMLInputElement).focus();
}

/** Adds the transaction, sending money going out as a negative amount */
async function createTransaction(): Promise<void> {
    const form = document.getElementById('transaction-form') as HTMLFormElement;
    if (!form.reportValidity()) return;

    const fields = new FormData(form);
    const amount = parseFloat(fields.get('amount') as string);
    const formData = new FormData();
    formData.append('title', fields.get('title') as string);
    formData.append('amount', String(fields.get('direction') === 'out' ? -amount : amount));
    formData.append('description', fields.get('description') as string);

    try {
        const response = await postOnce(`${apiUrl}/create`, formData);
        if (!response?.ok) return;
        response.announce();

        closeModal('transaction-modal');
        renderTransactions(response.data.transactions as Transaction[]);
    } catch {
        // The error has already been shown to the user
    }
}

/** Breaks a day's finances down into its orders, the profit per customer, and how many of each recipe were sold */
function renderServiceDetails(body: HTMLElement, transaction: ServiceTransaction): void {
    const service = transaction.service;
    const hours = document.createElement('p');
    hours.className = 'text-center text-sm';
    hours.textContent = `Open ${formatTime(service.started_at)} – ${service.ended_at !== null ? formatTime(service.ended_at) : 'now'}`
        + (service.satisfaction !== null ? ` · satisfaction ${formatSatisfaction(service.satisfaction)}` : '');
    body.appendChild(hours);

    body.appendChild(createSection('Orders', ['Time', 'Table', 'Ordered', 'Satisfaction', 'Price', 'Discount', 'Tip', 'Paid'],
        transaction.orders.map((order) => {
            const cancelled = order.status === 'cancelled';
            return {
                cells: [
                    order.ordered_at,
                    order.table ?? '—',
                    describeItems(order) + (cancelled ? ' (cancelled)' : ''),
                    formatSatisfaction(order.satisfaction),
                    formatMoney(order.total_price),
                    order.discount > 0 ? `-${formatMoney(order.discount)}` : '',
                    order.tip > 0 ? `+${formatMoney(order.tip)}` : '',
                    formatMoney(order.paid),
                ],
                muted: cancelled,
            };
        }),
        'No orders'));

    body.appendChild(createSection('Profit per customer', ['Customer', 'Portions', 'Satisfaction', 'Profit'],
        transaction.customers.map((customer) => ({
            cells: [customer.name, String(customer.portions), formatSatisfaction(customer.satisfaction), formatMoney(customer.profit)],
        })),
        'Nothing sold'));

    body.appendChild(createSection('Recipes sold', ['Recipe', 'Sold', 'Worth'],
        transaction.recipes.map((recipe) => ({
            cells: [recipe.name, `×${recipe.amount}`, formatMoney(recipe.total)],
        })),
        'Nothing sold'));
}

/** Lists what was ordered, counting portions of the same recipe together, such as "2× Stew, Ale" */
function describeItems(order: FinanceOrder): string {
    const counts = new Map<string, number>();
    order.items.forEach((item) => counts.set(item.name, (counts.get(item.name) ?? 0) + 1));

    return [...counts].map(([name, amount]) => amount > 1 ? `${amount}× ${name}` : name).join(', ') || '—';
}

/** Creates a titled table, where the last column holds amounts and is aligned right */
function createSection(title: string, headers: string[], rows: {cells: string[], muted?: boolean}[], empty: string): HTMLElement {
    const section = document.createElement('section');
    const heading = document.createElement('h4');
    heading.className = 'finance-section-title';
    heading.textContent = title;
    if (title !== '') section.appendChild(heading);

    if (rows.length === 0) {
        const note = document.createElement('p');
        note.className = 'text-gray-400 text-sm';
        note.textContent = empty;
        section.appendChild(note);
        return section;
    }

    const table = document.createElement('table');
    table.className = 'finance-table';
    const head = table.createTHead().insertRow();
    headers.forEach((header) => {
        const cell = document.createElement('th');
        cell.textContent = header;
        head.appendChild(cell);
    });

    const tbody = table.createTBody();
    for (const row of rows) {
        const tr = tbody.insertRow();
        tr.classList.toggle('muted', row.muted === true);
        row.cells.forEach((text) => tr.insertCell().textContent = text);
    }

    section.appendChild(table);
    return section;
}

//| Helpers

/** Shows an amount of money, coloured by whether it went in or out */
function setAmount(element: HTMLElement, amount: number, signed: boolean): void {
    element.textContent = signed && amount > 0 ? `+${formatMoney(amount)}` : formatMoney(amount);
    element.classList.add('finance-amount');
    element.classList.toggle('positive', amount > 0);
    element.classList.toggle('negative', amount < 0);
}

/** Formats a moment as Y-m-d H:i, as a readable date and time */
function formatDateTime(value: string): string {
    const date = new Date(value.replace(' ', 'T'));
    return `${date.toLocaleDateString(undefined, {day: 'numeric', month: 'long', year: 'numeric'})} ${formatTime(value)}`;
}

/** Takes the time out of a moment as Y-m-d H:i */
function formatTime(value: string): string {
    return value.slice(11, 16);
}

(<any>window).init                 = init;
(<any>window).openTransactionModal = openTransactionModal;
(<any>window).createTransaction    = createTransaction;
(<any>window).loadOverview         = loadOverview;
(<any>window).openSupplyModal      = openSupplyModal;
(<any>window).addSupplyItem        = addSupplyItem;
(<any>window).createSupplyOrder    = createSupplyOrder;
(<any>window).openModal            = openModal;
(<any>window).closeModal           = closeModal;
