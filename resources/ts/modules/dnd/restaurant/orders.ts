import {openModal, closeModal} from "../../../components/modal";
import {formatMoney} from "./shared";
import {createEmptyRow, createSpan, pluralize} from "./kitchen/elements";
import {getServiceState, onMenuFirst, post} from "./kitchen/state";
import {KitchenRecipe, Order, PendingOption} from "./kitchen/types";

/**
 * Taking and editing orders at a table. Once placed, an order is looked after from its details, and paid into the
 * shift total once it is finished
 */

export interface OrderTable {
    uuid: string;
    name: string;
}

export interface SeatedCustomer {
    uuid: string;
    name: string;
}

/** A single portion on the order being taken or edited, for one customer or, when null, for the table */
interface DraftItem {
    /** The uuid of the item when it is already on the order, or null for a new one */
    uuid: string | null;
    /** The recipe of a new item. Existing items keep the recipe they were ordered as */
    recipeUuid: string | null;
    name: string;
    price: number;
    customerUuid: string | null;
    /** Served items can't be taken off the order */
    served: boolean;
}

/** How many minutes a table may wait for its food before the service suffers, unless set otherwise when ordering */
const DEFAULT_WAIT_OFFSET = 10;

let orderTable: OrderTable | null = null;
let orderCustomers: SeatedCustomer[] = [];
let draftItems: DraftItem[] = [];
/** Whether the order in the modal is one of customers ordering by themselves, which is looked over rather than composed */
let autoMode = false;
/** The order being edited in the order modal, or null while taking a new one */
let editingOrder: Order | null = null;

//| Taking & editing an order

/**
 * Opens the order modal for a table. Recipes are picked from the list on the left, each adding a single portion to
 * the order on the right, where it is assigned to one of the customers seated at the table
 * @param table The table ordering
 * @param customers The customers seated at the table
 * @param order The order to edit, or null to take a new one
 */
export function openOrderModal(table: OrderTable, customers: SeatedCustomer[], order: Order | null = null): void {
    orderTable = table;
    orderCustomers = customers;
    editingOrder = order;
    draftItems = (order?.items ?? []).filter((item) => item.round === order!.round).map((item) => ({
        uuid: item.uuid,
        recipeUuid: item.recipe_uuid,
        name: item.name,
        price: item.price,
        customerUuid: item.customer_uuid,
        // A plate on its way can't be taken off the order either
        served: item.served || item.on_the_way,
    }));

    // A taken order is new as far as what was ordered goes, so it is placed rather than edited
    const editing = order !== null && order.status !== 'taken';
    // Customers who order by themselves have already picked, so the waiter only looks it over
    autoMode = order !== null && order.status === 'taken' && (draftItems.length > 0 || order.pending.length > 0);
    document.getElementById('order-modal-title')!.textContent = autoMode ? `Auto-orders for ${table.name}` : editing ? `Edit order for ${table.name}` : `Order for ${table.name}`;
    // The order stays closed while there are auto-orders to settle, as that is what is looked at first
    const closed = autoMode && getPendingOptions().length > 0;
    document.getElementById('order-menu-section')!.classList.toggle('hidden', autoMode);
    document.getElementById('order-items-section')!.classList.toggle('hidden', closed);
    document.getElementById('order-menu-toggle')!.classList.toggle('hidden', !autoMode);
    document.getElementById('order-menu-toggle')!.textContent = closed ? 'Show order' : 'Hide order';
    document.getElementById('order-place')!.textContent = editing ? 'Save order' : 'Place order';
    (document.getElementById('order-recipe-search') as HTMLInputElement).value = '';
    (document.getElementById('order-wait-offset') as HTMLInputElement).value = String(order?.wait_offset ?? DEFAULT_WAIT_OFFSET);

    renderOrderRecipes();
    renderPendingOptions();
    renderOrderItems();
    openModal('order-modal');
    // Ready to type, as most orders start with looking something up
    (document.getElementById('order-recipe-search') as HTMLInputElement).focus();
}

/** The recipes with variants opened in the recipe list, by uuid. Collapsed by default */
const expandedRecipes = new Set<string>();

/**
 * Lists the recipes that can be added, filtered by the search. A recipe with variants is a collapsed group showing
 * the range of their prices, which opens to list the recipe itself and each variant. Searching for a variant opens
 * its group
 */
function renderOrderRecipes(): void {
    const list = document.getElementById('order-recipes') as HTMLElement;
    const search = (document.getElementById('order-recipe-search') as HTMLInputElement).value.trim().toLowerCase();
    list.replaceChildren();

    const all = getServiceState()?.recipes ?? [];
    // A recipe is found by its name, its type or its category
    const matches = (recipe: KitchenRecipe) => [recipe.name, recipe.type, recipe.category ?? '']
        .some((text) => text.toLowerCase().includes(search));

    // The menu is split by type, such as meals and drinks, alphabetically. Variants share their base recipe's type
    const types = [...new Set(all.map((recipe) => recipe.type))].sort((a, b) => a.localeCompare(b));
    for (const type of types) {
        const section = onMenuFirst(all.filter((recipe) => recipe.parent_uuid === null && recipe.type === type));
        const rows = section.flatMap((base) => renderOrderRecipeGroup(base, onMenuFirst(all.filter((recipe) => recipe.parent_uuid === base.uuid)), matches, search));
        if (rows.length === 0) continue;

        const header = document.createElement('li');
        header.className = 'order-recipe-type';
        header.append(createSpan(type, ''), createSpan(String(section.length), 'font-normal'));
        list.append(header, ...rows);
    }

    if (list.childElementCount === 0) {
        list.appendChild(createEmptyRow(all.length === 0 ? 'No recipes yet' : 'No results', 'py-2'));
    }
}

/**
 * Creates the rows of the menu for a recipe and its variants, as far as they match the search. A recipe with variants
 * is a collapsed group showing the range of their prices, which opens to list the recipe itself and each variant.
 * Searching for a variant opens its group
 * @returns The rows, none when nothing matches
 */
function renderOrderRecipeGroup(base: KitchenRecipe, variants: KitchenRecipe[], matches: (recipe: KitchenRecipe) => boolean, search: string): HTMLElement[] {
    if (variants.length === 0) {
        return matches(base) ? [createOrderRecipeRow(base)] : [];
    }

    // The whole group is shown when the base recipe matches, otherwise only the variants that do
    const shown = matches(base) ? [base, ...variants] : variants.filter(matches);
    if (shown.length === 0) return [];

    const expanded = expandedRecipes.has(base.uuid) || (search !== '' && !matches(base));
    const prices = [base, ...variants].map((recipe) => recipe.price);
    const low = Math.min(...prices);
    const high = Math.max(...prices);

    const header = document.createElement('li');
    header.className = 'order-recipe order-recipe-group';
    header.classList.toggle('expanded', expanded);
    header.classList.toggle('off-menu', ![base, ...variants].some((recipe) => recipe.on_menu));
    header.append(
        createSpan(expanded ? '▾' : '▸', 'text-xs text-gray-500 w-3'),
        createSpan(base.name, 'flex-1 truncate'),
        createSpan(low === high ? formatMoney(low) : `${formatMoney(low)} – ${formatMoney(high)}`, 'text-xs text-gray-500 whitespace-nowrap'),
    );
    header.addEventListener('click', () => {
        if (!expandedRecipes.delete(base.uuid)) expandedRecipes.add(base.uuid);
        renderOrderRecipes();
    });

    if (!expanded) return [header];

    return [header, ...shown.map((recipe) => {
        const row = createOrderRecipeRow(recipe, recipe === base ? `${base.name} (base)` : recipe.name);
        row.classList.add('order-recipe-variant');
        return row;
    })];
}

/** Enter adds the first recipe found to the order, and escape clears the search rather than closing the modal */
function handleOrderSearchKey(event: KeyboardEvent): void {
    const input = event.target as HTMLInputElement;
    if (event.key === 'Enter') {
        event.preventDefault();
        document.querySelector<HTMLElement>('#order-recipes [data-orderable]')?.click();
    } else if (event.key === 'Escape' && input.value !== '') {
        event.preventDefault();
        event.stopPropagation();
        input.value = '';
        renderOrderRecipes();
    }
}

/** Creates a row of the recipe list, which adds a portion of the recipe to the order when clicked */
function createOrderRecipeRow(recipe: KitchenRecipe, label: string = recipe.name): HTMLElement {
    const row = document.createElement('li');
    row.className = 'order-recipe';
    row.dataset.orderable = '';
    row.classList.toggle('off-menu', !recipe.on_menu);
    row.append(
        createSpan(label, 'flex-1 truncate'),
        createSpan(formatMoney(recipe.price), 'text-xs text-gray-500 whitespace-nowrap'),
        createSpan('+', 'interactive font-semibold'),
    );

    row.addEventListener('click', () => {
        // Each click adds another portion, for the first customer without one yet, so a round is quick to take
        draftItems.push({
            uuid: null,
            recipeUuid: recipe.uuid,
            name: recipe.name,
            price: recipe.price,
            customerUuid: suggestCustomer(recipe),
            served: false,
        });
        renderOrderItems();
    });

    return row;
}

/** Suggests the first seated customer that hasn't been given this recipe yet, or the table when everyone has */
function suggestCustomer(recipe: KitchenRecipe): string | null {
    const given = new Set(draftItems.filter((item) => item.recipeUuid === recipe.uuid).map((item) => item.customerUuid));
    return orderCustomers.find((customer) => !given.has(customer.uuid))?.uuid ?? null;
}

/** Lists the portions on the order, each with the one customer it is for */
function renderOrderItems(): void {
    const list = document.getElementById('order-items') as HTMLElement;
    list.replaceChildren();

    draftItems.forEach((item, index) => {
        const row = document.createElement('li');
        row.className = 'order-item';
        row.classList.toggle('served', item.served);

        const customer = document.createElement('select');
        customer.className = 'underlined text-sm w-32';
        customer.appendChild(new Option('Table', ''));
        for (const seated of orderCustomers) {
            customer.appendChild(new Option(seated.name, seated.uuid));
        }
        customer.value = item.customerUuid ?? '';
        customer.disabled = autoMode && item.uuid !== null;
        customer.addEventListener('change', () => item.customerUuid = customer.value === '' ? null : customer.value);

        // What has been brought to the table stays on the order
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'px-1';
        remove.title = 'Remove from the order';
        remove.innerHTML = '&times;';
        remove.classList.toggle('invisible', item.served);
        remove.addEventListener('click', () => {
            draftItems.splice(index, 1);
            renderOrderItems();
        });

        row.append(
            createSpan(item.served ? `✓ ${item.name}` : item.name, 'flex-1 truncate'),
            customer,
            createSpan(formatMoney(item.price), 'min-w-14 text-right text-sm whitespace-nowrap'),
            remove,
        );
        list.appendChild(row);
    });

    if (list.childElementCount === 0) {
        list.appendChild(createEmptyRow('No items yet', 'py-6'));
    }

    const total = draftItems.reduce((sum, item) => sum + item.price, 0);
    const portions = draftItems.length;
    document.getElementById('order-total')!.textContent = `${pluralize(portions, 'portion', 'portions')}, ${formatMoney(total)}`;
    // The auto-orders are settled before the order is placed
    (document.getElementById('order-place') as HTMLButtonElement).disabled = portions === 0 || getPendingOptions().length > 0;
}

//| Auto-orders

/** Gets what the auto-orders of the table leave to be settled, as the service state has it */
function getPendingOptions(): PendingOption[] {
    if (editingOrder === null) return [];

    return getServiceState()?.orders.find((order) => order.uuid === editingOrder!.uuid)?.pending ?? [];
}

/** Describes what a customer asks for: the recipe they set, or the criteria of the recipe they want recommended */
function describeRequest(option: PendingOption): string {
    if (!option.recommendation) return getServiceState()?.recipes.find((recipe) => recipe.uuid === option.recipe_uuid)?.name ?? 'a recipe';

    const criteria = [
        option.type,
        ...option.categories,
        ...option.forbidden_categories.map((category) => `no ${category}`),
        ...option.tags.map((tag) => `#${tag}`),
        ...option.forbidden_tags.map((tag) => `no #${tag}`),
        ...option.ingredients.map((ingredient) => `with ${ingredient}`),
        ...option.forbidden_ingredients.map((ingredient) => `without ${ingredient}`),
    ].filter((part) => part !== null);
    return `a recommendation, ${criteria.join(' ')}`;
}

/** Lists what the auto-orders of the table leave to be settled, hiding the list once nothing does */
function renderPendingOptions(): void {
    const pending = getPendingOptions();
    document.getElementById('order-pending-section')!.classList.toggle('hidden', pending.length === 0);
    document.getElementById('order-pending')!.replaceChildren(...pending.map(createPendingRow));
}

/**
 * Creates the row of a part of an auto-order, where a recipe is picked for it or it is taken off. A recipe the customer
 * asked for by name is ordered as it is while it can be made, and otherwise another can be picked, which costs the
 * a point of service unless it is a variant of it. Taking it off costs a point of satisfaction
 */
function createPendingRow(option: PendingOption): HTMLElement {
    const row = document.createElement('li');
    row.className = 'order-item order-item-pending';

    const refuse = document.createElement('button');
    refuse.type = 'button';
    refuse.className = 'cancel_interactive px-2 text-sm';
    refuse.textContent = "Can't accept";
    refuse.title = 'Takes it off the order, which costs a point of satisfaction';
    refuse.addEventListener('click', () => settlePendingOption(option, null));

    // With nothing to pick, only the reason is shown and the part can be taken off, or an alternative suggested
    if (option.reason !== null) {
        const request = createSpan(`${option.customer_name}: ${describeRequest(option)}`, 'flex-1 truncate');
        const reason = createSpan(option.reason, 'order-item-reason');
        if (option.substitutes.length === 0) {
            row.append(request, refuse, reason);
            return row;
        }

        const suggest = document.createElement('button');
        suggest.type = 'button';
        suggest.className = 'interactive px-2 text-sm';
        suggest.textContent = 'Suggest alternative';
        suggest.title = 'Offers something else, which costs a point of service or two';
        suggest.addEventListener('click', () => row.replaceChildren(request, ...createSubstitutePicker(option), refuse));
        row.append(request, suggest, refuse, reason);
        return row;
    }

    // A recipe set by name has nothing to choose from unless variants or substitutes are accepted
    const fixed = !option.recommendation && option.choices.length <= 1;
    let pick: () => string;
    let choice: HTMLElement;
    const accept = document.createElement('button');
    if (fixed) {
        const recipe = option.choices[0];
        choice = createSpan(formatMoney(recipe.price), 'text-sm');
        pick = () => recipe.uuid;
    } else {
        const select = document.createElement('select');
        select.className = 'underlined text-sm w-40';
        if (option.recommendation) select.appendChild(new Option('Pick a recipe', ''));
        for (const recipe of option.choices) {
            const entry = new Option(`${recipe.name}${recipe.penalty ? ' (-1 service)' : ''} · ${formatMoney(recipe.price)}${recipe.over_budget ? ' · over budget' : ''}`, recipe.uuid);
            entry.disabled = recipe.over_budget;
            select.appendChild(entry);
        }
        const preset = option.choices.find((recipe) => recipe.uuid === option.recipe_uuid && !recipe.over_budget);
        select.value = preset?.uuid ?? '';
        if (select.value === '') select.selectedIndex = option.recommendation ? 0 : option.choices.findIndex((recipe) => !recipe.over_budget);
        select.addEventListener('change', () => accept.disabled = select.value === '');
        choice = select;
        pick = () => select.value;
    }

    accept.type = 'button';
    accept.className = 'interactive px-2 text-sm';
    accept.textContent = 'Order';
    accept.disabled = pick() === '';
    accept.addEventListener('click', () => settlePendingOption(option, pick()));

    row.append(createSpan(`${option.customer_name}: ${describeRequest(option)}`, 'flex-1 truncate'), choice, accept, refuse);
    return row;
}

/** Creates the list of substitutes for a part of an auto-order and the button to order the one picked from it */
function createSubstitutePicker(option: PendingOption): HTMLElement[] {
    const select = document.createElement('select');
    select.className = 'underlined text-sm w-40';
    for (const recipe of option.substitutes) {
        const entry = new Option(`${recipe.name} (-${recipe.penalty} service) · ${formatMoney(recipe.price)}${recipe.over_budget ? ' · over budget' : ''}`, recipe.uuid);
        entry.disabled = recipe.over_budget;
        select.appendChild(entry);
    }
    select.selectedIndex = option.substitutes.findIndex((recipe) => !recipe.over_budget);

    const accept = document.createElement('button');
    accept.type = 'button';
    accept.className = 'interactive px-2 text-sm';
    accept.textContent = 'Order';
    accept.addEventListener('click', () => settlePendingOption(option, select.value));
    return [select, accept];
}

/** Orders the recipe picked for a part of an auto-order, or takes it off the order when none is given */
async function settlePendingOption(option: PendingOption, recipeUuid: string | null): Promise<void> {
    if (editingOrder === null) return;

    const settled = await post(`/order/${editingOrder.uuid}/auto-order`, JSON.stringify({
        customer_uuid: option.customer_uuid,
        index: option.index,
        recipe_uuid: recipeUuid,
    }));
    if (!settled) return;

    // What was ordered for it is now on the order
    const known = new Set(draftItems.map((item) => item.uuid));
    const order = getServiceState()!.orders.find((candidate) => candidate.uuid === editingOrder!.uuid);
    for (const item of order?.items ?? []) {
        if (known.has(item.uuid) || item.round !== order!.round) continue;

        draftItems.push({uuid: item.uuid, recipeUuid: item.recipe_uuid, name: item.name, price: item.price, customerUuid: item.customer_uuid, served: false});
    }

    renderPendingOptions();
    renderOrderItems();
}

/** Places the order being taken, or saves the one being edited */
async function placeOrder(): Promise<void> {
    const offset = document.getElementById('order-wait-offset') as HTMLInputElement;
    if (orderTable === null || draftItems.length === 0 || !offset.reportValidity()) return;

    // Sent as JSON, as the items are nested. Existing items are sent by their uuid, new ones by their recipe
    const items = draftItems.map((item) => item.uuid !== null
        ? {uuid: item.uuid, customer_uuid: item.customerUuid}
        : {recipe_uuid: item.recipeUuid, customer_uuid: item.customerUuid});
    const wait_offset = Number(offset.value);

    const saved = editingOrder !== null
        ? await post(`/order/${editingOrder.uuid}/edit`, JSON.stringify({items, wait_offset}))
        : await post('/order', JSON.stringify({table_uuid: orderTable.uuid, items, wait_offset}));

    if (saved) {
        editingOrder = null;
        closeModal('order-modal');
    }
}

/** Opens or closes the order of the auto-order modal, along with the menu to add what the customers didn't order by themselves */
function toggleOrderMenu(): void {
    const closed = document.getElementById('order-items-section')!.classList.toggle('hidden');
    document.getElementById('order-menu-section')!.classList.toggle('hidden', closed);
    document.getElementById('order-menu-toggle')!.textContent = closed ? 'Show order' : 'Hide order';
}

/** Cancels the modal. An order that is only being taken is called off with it, as it can't be left half taken */
async function cancelOrderTaking(): Promise<void> {
    const taken = editingOrder !== null && editingOrder.status === 'taken' ? editingOrder : null;
    if (taken !== null && !await post(`/order/${taken.uuid}/cancel`)) return;

    editingOrder = null;
    closeModal('order-modal');
}

(<any>window).placeOrder           = placeOrder;
(<any>window).cancelOrderTaking    = cancelOrderTaking;
(<any>window).toggleOrderMenu      = toggleOrderMenu;
(<any>window).renderOrderRecipes   = renderOrderRecipes;
(<any>window).handleOrderSearchKey = handleOrderSearchKey;
