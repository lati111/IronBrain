import {closeModal, openModal} from "../../../../components/modal";
import {cloneTemplate, setFormValues, setModalMode} from "../dom";
import {refreshMoneyInputs, setupMoneyInput} from "../shared";
import {attachTagAutocomplete} from "../tags";
import {Guest, OrderMeal, OrderOption, postGuestlist, state} from "./state";

/** The guests of the guestlist, the modal to edit them, and the options of their auto-order */

//| Describing

/** Describes an option by its recipe, or by the criteria it looks for */
export function describeOption(option: OrderOption): string {
    const chance = option.chance < 100 ? `${option.chance}% ` : '';
    if (option.recipe_uuid !== null) {
        const name = state.guestlist.recipes.find((recipe) => recipe.uuid === option.recipe_uuid)?.name ?? 'unknown recipe';
        const accepts = [option.accepts_variants ? 'variants' : null, option.accepts_substitutes ? 'substitutes' : null].filter((part) => part !== null);
        return chance + (accepts.length === 0 ? name : `${name} (accepts ${accepts.join(' and ')})`);
    }

    const criteria = [
        option.type,
        ...option.categories,
        ...option.forbidden_categories.map((category) => `no ${category}`),
        ...option.tags.map((tag) => `#${tag}`),
        ...option.forbidden_tags.map((tag) => `no #${tag}`),
        ...option.ingredients.map((ingredient) => `with ${ingredient}`),
        ...option.forbidden_ingredients.map((ingredient) => `without ${ingredient}`),
    ].filter((part) => part !== null);
    const substitutes = option.accepts_substitutes && !option.recommendation ? ' (accepts substitutes)' : '';
    return `${chance}${option.recommendation ? 'recommended' : 'any'} ${criteria.join(' ')}${substitutes}`;
}

/** Describes what a guest orders by themselves */
export function describeOrder(guest: Guest): string {
    if (guest.manual_order || guest.auto_order.length === 0) return 'Orders at the table';

    return guest.auto_order.map(describeOption).join(', ');
}

//| Order options

/** Gets the types the recipes have, in alphabetical order */
function getTypes(): string[] {
    return [...new Set(state.guestlist.recipes.map((recipe) => recipe.type))].sort();
}

/**
 * Counts how often each value comes up, lowercase as the server keeps them, which the autocomplete suggests from
 * @param values The values, where empty ones are left out
 * @return The number of times each value is in the list
 */
function countValues(values: (string | null)[]): Record<string, number> {
    const counts: Record<string, number> = {};
    for (const value of values) {
        if (value === null || value === '') continue;
        counts[value.toLowerCase()] = (counts[value.toLowerCase()] ?? 0) + 1;
    }
    return counts;
}

const ORDER_MEALS: OrderMeal[] = ['main', 'lunch', 'extended'];

/** Gets the list the options of a meal are in */
function getOptionList(meal: OrderMeal): HTMLElement {
    return document.querySelector(`[data-order-options="${meal}"]`) as HTMLElement;
}

/** Shows the tab of a meal */
export function switchOrderTab(meal: OrderMeal): void {
    document.querySelectorAll<HTMLElement>('.order-tab').forEach((button) => {
        button.classList.toggle('active', button.dataset.orderTab === meal);
    });
    document.querySelectorAll<HTMLElement>('.order-panel').forEach((panel) => {
        panel.classList.toggle('hidden', panel.dataset.orderPanel !== meal);
    });
}

/** Shows how many options each tab holds */
function countOrderOptions(): void {
    for (const meal of ORDER_MEALS) {
        const count = getOptionList(meal).children.length;
        document.querySelector(`[data-order-count="${meal}"]`)!.textContent = count === 0 ? '' : `(${count})`;
    }
}

/** Gets the field of an option row */
function getOptionField(row: HTMLElement, name: string): HTMLInputElement | HTMLSelectElement {
    return row.querySelector(`[data-option="${name}"]`) as HTMLInputElement | HTMLSelectElement;
}

/**
 * Adds an option to the list of a meal in the modal
 * @param meal The meal the option is for
 * @param option The option to show, or none for an empty one
 */
export function addOrderOption(meal: OrderMeal, option: OrderOption | null = null): void {
    const row = cloneTemplate('order-option-template');
    getOptionList(meal).append(row);

    const recipe = getOptionField(row, 'recipe_uuid') as HTMLSelectElement;
    recipe.append(new Option('Any recipe that fits the criteria', ''));
    recipe.append(...state.guestlist.recipes.map((recipe) => new Option(recipe.name, recipe.uuid)));
    recipe.value = option?.recipe_uuid ?? '';
    // A set recipe has no use for criteria, and variants only exist for a set recipe
    const showFields = () => {
        row.querySelectorAll('[data-field="criteria"]').forEach((field) => field.classList.toggle('hidden', recipe.value !== ''));
        row.querySelectorAll('[data-field="recipe"]').forEach((field) => field.classList.toggle('hidden', recipe.value === ''));
    };
    recipe.addEventListener('change', showFields);
    showFields();

    getOptionField(row, 'chance').value = String(option?.chance ?? 100);
    (getOptionField(row, 'accepts_variants') as HTMLInputElement).checked = option?.accepts_variants ?? true;
    (getOptionField(row, 'accepts_substitutes') as HTMLInputElement).checked = option?.accepts_substitutes ?? true;
    (getOptionField(row, 'recommendation') as HTMLInputElement).checked = option?.recommendation ?? false;

    // The first type is the default
    const type = getOptionField(row, 'type') as HTMLSelectElement;
    type.append(...getTypes().map((name) => new Option(name)));
    if (option?.type) type.value = option.type;

    const lists: [keyof OrderOption, () => Record<string, number>][] = [
        ['categories', () => countValues(state.guestlist.recipes.map((recipe) => recipe.category))],
        ['forbidden_categories', () => countValues(state.guestlist.recipes.map((recipe) => recipe.category))],
        ['tags', () => state.guestlist.tag_counts],
        ['forbidden_tags', () => state.guestlist.tag_counts],
        ['ingredients', () => countValues(state.guestlist.ingredients.map((ingredient) => ingredient.name))],
        ['forbidden_ingredients', () => countValues(state.guestlist.ingredients.map((ingredient) => ingredient.name))],
    ];
    for (const [name, suggestions] of lists) {
        const field = getOptionField(row, name) as HTMLInputElement;
        field.value = (option?.[name] as string[] | undefined ?? []).join(', ');
        attachTagAutocomplete(field, suggestions);
    }

    const budget = getOptionField(row, 'budget') as HTMLInputElement;
    budget.value = option?.budget?.toString() ?? '';
    setupMoneyInput(budget);

    row.querySelector('[data-action="remove-option"]')!.addEventListener('click', () => {
        row.remove();
        countOrderOptions();
    });
    countOrderOptions();
}

/** Reads the comma separated tags of a field */
function readTags(field: HTMLInputElement | HTMLSelectElement): string[] {
    return field.value.split(',').map((tag) => tag.trim()).filter((tag) => tag !== '');
}

/** Reads the options of the order in the modal, the main meal first, then lunch, then the extended meal */
export function readOrderOptions(): OrderOption[] {
    return ORDER_MEALS.flatMap((meal) => [...getOptionList(meal).children].map((element) => {
        const row = element as HTMLElement;
        const recipeUuid = getOptionField(row, 'recipe_uuid').value;
        const budget = getOptionField(row, 'budget').value;
        const chance = getOptionField(row, 'chance').value;
        const checked = (name: string) => (getOptionField(row, name) as HTMLInputElement).checked;
        return {
            meal,
            recipe_uuid: recipeUuid || null,
            chance: chance === '' ? 100 : Number(chance),
            // What is hidden for the kind of option is left out
            accepts_variants: checked('accepts_variants'),
            accepts_substitutes: checked('accepts_substitutes'),
            recommendation: recipeUuid ? false : checked('recommendation'),
            type: recipeUuid ? null : getOptionField(row, 'type').value || null,
            categories: recipeUuid ? [] : readTags(getOptionField(row, 'categories')),
            forbidden_categories: recipeUuid ? [] : readTags(getOptionField(row, 'forbidden_categories')),
            tags: recipeUuid ? [] : readTags(getOptionField(row, 'tags')),
            forbidden_tags: recipeUuid ? [] : readTags(getOptionField(row, 'forbidden_tags')),
            ingredients: recipeUuid ? [] : readTags(getOptionField(row, 'ingredients')),
            forbidden_ingredients: recipeUuid ? [] : readTags(getOptionField(row, 'forbidden_ingredients')),
            budget: recipeUuid || budget === '' ? null : Number(budget),
        };
    }));
}

//| Guest modal

/**
 * Opens the modal to edit the order of a guest on the list
 * @param uuid The uuid of the guest
 */
export function openGuestModal(uuid: string): void {
    const guests = [...state.guestlist.groups.flatMap((group) => group.guests), ...state.guestlist.unassigned];
    fillGuestModal(guests.find((guest) => guest.uuid === uuid)!, 'guest');
}

/**
 * Opens the modal to save a random guest, or to edit a saved one
 * @param uuid The uuid of the preset to edit, or null to save a new one
 */
export function openPresetModal(uuid: string | null): void {
    closeModal('presets-modal');
    fillGuestModal(state.guestlist.presets.find((preset) => preset.uuid === uuid) ?? null, 'preset');
}

/**
 * Fills the guest modal with a guest or preset and opens it. A guest is a customer, so only their order can be edited
 * @param guest The guest or preset to edit, or null to create a preset
 * @param kind Whether the modal is for a guest on the list, or for a random guest preset
 */
function fillGuestModal(guest: Guest | null, kind: 'guest' | 'preset'): void {
    state.guestKind = kind;
    state.editing.guest = guest?.uuid ?? null;

    const form = document.getElementById('guest-form') as HTMLFormElement;
    setFormValues(form, {
        name: guest?.name ?? '',
        hidden_name: guest?.hidden_name ?? '',
        description: guest?.description ?? '',
        tip_expectation: String(guest?.tip_expectation ?? 1),
        tip_rate: String(guest?.tip_rate ?? 5),
        tip_cap: String(guest?.tip_cap ?? 20),
        budget: guest?.budget?.toString() ?? '',
        lunch_budget: guest?.meals.lunch.budget?.toString() ?? '',
        lunch_chance: String(guest?.meals.lunch.chance ?? 0),
        extended_budget: guest?.meals.extended.budget?.toString() ?? '',
        extended_chance: String(guest?.meals.extended.chance ?? 0),
        kitchen_preference: guest?.kitchen_preference ?? 'prefers',
        sales_preference: guest?.sales_preference ?? 'prefers',
        menu_preference: guest?.menu_preference ?? 'on_menu',
        stay_min: String(guest?.stay_min ?? 45),
        stay_max: String(guest?.stay_max ?? 75),
        extension_min: String(guest?.extension_min ?? 45),
        extension_max: String(guest?.extension_max ?? 75),
        max_stay: String(guest?.max_stay ?? 180),
        rarity: String(guest?.rarity ?? 3),
    });
    document.querySelectorAll<HTMLInputElement>('[data-preset-phase]').forEach((box) => {
        box.checked = guest?.phases?.includes(box.dataset.presetPhase!) ?? true;
    });
    refreshMoneyInputs(form);

    (form.elements.namedItem('manual_order') as HTMLInputElement).checked = guest?.manual_order ?? false;
    syncOrderFields();

    for (const meal of ORDER_MEALS) {
        getOptionList(meal).replaceChildren();
    }
    for (const option of guest?.auto_order ?? []) {
        addOrderOption(option.meal ?? 'main', option);
    }
    countOrderOptions();
    switchOrderTab('main');

    document.getElementById('guest-person')!.classList.toggle('hidden', kind === 'guest');
    for (const id of ['guest-rarity', 'guest-phases']) document.getElementById(id)!.classList.toggle('hidden', kind === 'guest');
    setModalMode('guest', kind === 'guest' ? 'Auto-order' : 'Random Guest', guest !== null);
    // A guest is taken off the list from the list itself
    document.getElementById('guest-modal-delete')!.classList.toggle('hidden', kind === 'guest' || guest === null);
    if (kind === 'guest') document.getElementById('guest-modal-title')!.textContent = `${guest!.name}'s Auto-order`;
    openModal('guest-modal');
}

/** Shows the guest's order only while they do not order manually */
export function syncOrderFields(): void {
    const form = document.getElementById('guest-form') as HTMLFormElement;
    const manual = (form.elements.namedItem('manual_order') as HTMLInputElement).checked;

    document.getElementById('guest-own-order')!.classList.toggle('hidden', manual);
}

/** Saves the order of the guest in the modal, or creates or saves the random guest */
export async function saveGuest(): Promise<void> {
    const form = document.getElementById('guest-form') as HTMLFormElement;
    if (!form.reportValidity()) return;

    const values = Object.fromEntries(new FormData(form).entries());
    const order = {
        tip_expectation: values.tip_expectation,
        tip_rate: values.tip_rate,
        tip_cap: values.tip_cap,
        budget: values.budget === '' ? null : values.budget,
        kitchen_preference: values.kitchen_preference,
        sales_preference: values.sales_preference,
        menu_preference: values.menu_preference,
        auto_order: readOrderOptions(),
        meals: {
            lunch: {chance: Number(values.lunch_chance), budget: values.lunch_budget === '' ? null : values.lunch_budget},
            extended: {chance: Number(values.extended_chance), budget: values.extended_budget === '' ? null : values.extended_budget},
        },
        manual_order: values.manual_order === 'on',
        stay_min: Number(values.stay_min),
        stay_max: Number(values.stay_max),
        extension_min: Number(values.extension_min),
        extension_max: Number(values.extension_max),
        max_stay: Number(values.max_stay),
    };
    const path = state.guestKind === 'guest'
        ? `/guest/${state.editing.guest}/edit`
        : (state.editing.guest === null ? '/preset/create' : `/preset/${state.editing.guest}/edit`);
    const {lunch_budget, lunch_chance, extended_budget, extended_chance, ...person} = values;
    const phases = [...document.querySelectorAll<HTMLInputElement>('[data-preset-phase]:checked')].map((box) => box.dataset.presetPhase);
    if (state.guestKind === 'preset' && phases.length === 0) {
        alert('Choose at least one phase');
        return;
    }
    if (await postGuestlist(path, state.guestKind === 'guest' ? order : {...person, ...order, phases}) === null) return;

    closeModal('guest-modal');
}

/**
 * Deletes a random guest, after asking
 * @param uuid The uuid of the preset
 * @return Whether it was deleted
 */
export async function deletePreset(uuid: string): Promise<boolean> {
    if (!confirm('Delete this random guest and remove it from every day?')) return false;

    return await postGuestlist(`/preset/${uuid}/delete`) !== null;
}

/** Deletes the random guest in the modal */
export async function deleteGuest(): Promise<void> {
    if (state.editing.guest === null) return;
    if (!await deletePreset(state.editing.guest)) return;

    closeModal('guest-modal');
}

//| Guestlist

/** Takes a guest off the list of the day, which leaves the customer or the preset itself alone */
export async function removeGuest(uuid: string): Promise<void> {
    await postGuestlist(`/guest/${uuid}/delete`);
}

/**
 * Moves a guest into a group, or out of their group
 * @param uuid The uuid of the guest
 * @param groupUuid The uuid of the group, or null for none
 */
export async function moveGuest(uuid: string, groupUuid: string | null): Promise<void> {
    await postGuestlist(`/guest/${uuid}/move`, {group_uuid: groupUuid});
}

/**
 * Adds a customer to the list of the shown day
 * @param uuid The uuid of the customer
 * @param groupUuid The uuid of the group they join, or null for none
 */
export async function addCustomer(uuid: string, groupUuid: string | null): Promise<void> {
    await postGuestlist('/guest/add', {customer_uuid: uuid, group_uuid: groupUuid});
}

/** Adds a random guest made from the preset picked in the dropdown to the list of the shown day, in the phase picked */
export async function addRandomGuest(): Promise<void> {
    const preset = document.getElementById('random-preset') as HTMLSelectElement;
    if (preset.value === '') return;

    const phase = document.getElementById('random-phase') as HTMLSelectElement;
    await postGuestlist('/guest/add', {preset_uuid: preset.value, phase: phase.value});
}
