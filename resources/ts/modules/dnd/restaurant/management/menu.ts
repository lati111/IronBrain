import {openModal} from "../../../../components/modal";
import {toast} from "../../../../main";
import {cloneTemplate} from "../dom";
import {setField} from "../shared";
import {getRecipeTypes, postInventory, state} from "./inventory";
import {RecipeType} from "./types";

/** The menu: the recipes guests can order, which are saved as presets and loaded again. Players can change it too */

/** What the recipes of a type without a category are listed under */
const NO_CATEGORY = 'No category';

export function openMenuModal(): void {
    renderMenu();
    openModal('menu-modal');
}

//| Rendering

/** Renders the presets and the recipes, by type and then by category, with the variants under their base recipe */
export function renderMenu(): void {
    renderPresets();

    const list = document.getElementById('menu-list') as HTMLElement;
    list.replaceChildren();

    for (const type of getRecipeTypes()) {
        const section = cloneTemplate('menu-type-template');
        setField(section, 'name', type);
        const groups = section.querySelector('[data-field="groups"]') as HTMLElement;

        const ofType = state.inventory.recipes.filter((recipe) => recipe.type === type);
        for (const category of getMenuCategories(ofType)) {
            const members = ofType.filter((recipe) => (recipe.category ?? NO_CATEGORY) === category);
            groups.appendChild(createMenuGroup(category, members));
        }

        list.appendChild(section);
    }

    if (list.childElementCount === 0) {
        list.appendChild(cloneTemplate('menu-empty-template'));
    }
}

/** The categories of recipes alphabetically, with the recipes that have none last */
function getMenuCategories(recipes: RecipeType[]): string[] {
    const categories = [...new Set(recipes.map((recipe) => recipe.category ?? NO_CATEGORY))];
    return categories.sort((a, b) => Number(a === NO_CATEGORY) - Number(b === NO_CATEGORY) || a.localeCompare(b));
}

function createMenuGroup(category: string, members: RecipeType[]): HTMLElement {
    const group = cloneTemplate('menu-group-template');
    setField(group, 'name', category);

    const toggle = group.querySelector('[data-field="toggle"]') as HTMLInputElement;
    const onMenu = members.filter((recipe) => recipe.on_menu).length;
    toggle.checked = onMenu === members.length;
    toggle.indeterminate = onMenu > 0 && onMenu < members.length;
    toggle.addEventListener('change', () => setOnMenu(members, toggle.checked));

    // A variant is listed under its base recipe, or on its own when that is in another group
    const rows = group.querySelector('[data-field="recipes"]') as HTMLElement;
    const bases = members.filter((recipe) => !members.some((other) => other.uuid === recipe.parent_uuid));
    for (const base of bases) {
        rows.appendChild(createMenuRow(base, false));
        for (const variant of members.filter((recipe) => recipe.parent_uuid === base.uuid)) {
            rows.appendChild(createMenuRow(variant, true));
        }
    }

    return group;
}

function createMenuRow(recipe: RecipeType, variant: boolean): HTMLElement {
    const row = cloneTemplate('menu-row-template');
    setField(row, 'name', recipe.name);
    row.classList.toggle('menu-variant', variant);

    const toggle = row.querySelector('[data-field="toggle"]') as HTMLInputElement;
    toggle.checked = recipe.on_menu;
    toggle.setAttribute('dusk', `menu-recipe-${recipe.uuid}`);
    toggle.addEventListener('change', () => setOnMenu([recipe], toggle.checked));

    return row;
}

function renderPresets(): void {
    const select = document.getElementById('menu-preset-select') as HTMLSelectElement;
    const chosen = select.value;

    select.replaceChildren(new Option('Choose a saved menu...', ''));
    for (const preset of state.inventory.menu_presets) {
        select.appendChild(new Option(preset.name, preset.uuid));
    }
    select.value = state.inventory.menu_presets.some((preset) => preset.uuid === chosen) ? chosen : '';
}

//| Changing

async function setOnMenu(recipes: RecipeType[], onMenu: boolean): Promise<void> {
    const data = new FormData();
    for (const recipe of recipes) {
        data.append('recipes[]', recipe.uuid);
    }
    data.append('on_menu', onMenu ? '1' : '0');

    await postMenu('/menu/recipes', data);
}

/** Saves the menu as it is now as a new preset, named in the field next to the button */
export async function saveMenuPreset(): Promise<void> {
    const input = document.getElementById('menu-preset-name') as HTMLInputElement;
    if (input.value.trim() === '') {
        toast('Enter a name for the menu');
        return;
    }

    const data = new FormData();
    data.append('name', input.value.trim());

    const response = await postMenu('/menu/preset/create', data, true);
    if (response === null) return;

    input.value = '';
    (document.getElementById('menu-preset-select') as HTMLSelectElement).value = response.uuid;
}

/** Puts exactly the recipes of the chosen preset on the menu */
export async function loadMenuPreset(): Promise<void> {
    const uuid = getChosenPreset();
    if (uuid !== null) await postMenu(`/menu/preset/${uuid}/load`, new FormData(), true);
}

/** Replaces the chosen preset with the menu as it is now */
export async function updateMenuPreset(): Promise<void> {
    const uuid = getChosenPreset();
    if (uuid !== null) await postMenu(`/menu/preset/${uuid}/update`, new FormData(), true);
}

/** The uuid of the preset chosen in the dropdown, or null after asking to choose one when there is none */
function getChosenPreset(): string | null {
    const uuid = (document.getElementById('menu-preset-select') as HTMLSelectElement).value;
    if (uuid === '') toast('Choose a saved menu first');

    return uuid === '' ? null : uuid;
}

/**
 * Posts a change to the menu and shows the menu it leaves
 * @param announce Whether to show the message the server responds with
 * @return The response data, or null when the request failed
 */
async function postMenu(path: string, data: FormData, announce: boolean = false): Promise<any | null> {
    // Switching a recipe back and forth sends the same request again, which is meant
    const response = await postInventory(`${state.apiUrl}${path}`, data, announce, true);
    if (response !== null) renderMenu();

    return response;
}
