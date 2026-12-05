import {openModal} from "../../../../components/modal";
import {setField} from "../shared";
import {setFormValues, setIcon, setModalMode} from "../dom";
import {openAmountModal} from "./amount-modal";
import {attachTagAutocomplete} from "../tags";
import {describe, generalStorage, getDefinition, getIcon, getIngredientCategories, getTagCounts, itemKey, postInventory, state} from "./inventory";
import {createListRow, saveTypeForm} from "./sidebar";
import {addToGeneral} from "./storages";
import {COOKER_MODIFIER_CATEGORY, EQUIPMENT_STATS, EquipmentBase, EquipmentType, IngredientType, ItemType, TYPE_LABELS} from "./types";

/** The ingredient and equipment types, which are stored in the storage spaces */

//| Sidebar rows

/** Renders the sidebar rows for ingredients or equipment, returning how many types exist before filtering */
export function renderTypeRows(itemType: ItemType, list: HTMLElement, search: string): number {
    const types: (IngredientType | EquipmentType)[] = itemType === 'ingredient' ? state.inventory.ingredients : state.inventory.equipment;
    const matches = types.filter((type) => {
        const haystack = 'category_label' in type ? `${type.name} ${type.category_label}` : type.name;
        return haystack.toLowerCase().includes(search);
    });

    for (const type of matches) {
        const row = createListRow();
        setIcon(row, getIcon(type));
        setField(row, 'name', type.name);

        const unsaved = generalStorage.get(itemKey(itemType, type.uuid))?.amount ?? 0;
        setField(row, 'stored', unsaved > 0 ? `${type.stored} (+${unsaved})` : `${type.stored}`);
        row.title = describe(itemType, type.uuid);

        row.querySelector('[data-action="edit"]')!.addEventListener('click', () => {
            itemType === 'ingredient' ? openIngredientModal(type.uuid) : openEquipmentModal(type.uuid);
        });

        // Tools that don't require storage are owned rather than stored, so they can also be taken away here
        const removeButton = row.querySelector('[data-action="remove"]') as HTMLElement;
        removeButton.classList.toggle('hidden', !isUnstoredTool(type) || type.stored === 0);
        if (isUnstoredTool(type)) {
            removeButton.addEventListener('click', () => {
                openAmountModal(`Remove ${type.name}`, 1, type.stored, (amount) => adjustOwned(type.uuid, -amount));
            });
        }

        row.querySelector('[data-action="add"]')!.addEventListener('click', () => openAddModal(itemType, type.uuid));

        list.appendChild(row);
    }

    return types.length;
}

/** Whether a type is equipment that doesn't require storage, which is owned rather than stored */
function isUnstoredTool(type: IngredientType | EquipmentType | null): boolean {
    return type !== null && 'requires_storage' in type && type.requires_storage === false;
}

/** Asks how many of a type to add: to the owned tools when it doesn't require storage, or else to general storage */
function openAddModal(itemType: ItemType, uuid: string): void {
    const type = getDefinition(itemType, uuid);
    const name = type?.name ?? TYPE_LABELS[itemType];

    if (isUnstoredTool(type)) {
        openAmountModal(`Add ${name}`, 1, null, (amount) => adjustOwned(uuid, amount));
    } else {
        openAmountModal(`Add ${name} to general storage`, 1, null, (amount) => addToGeneral(itemType, uuid, amount), itemType === 'ingredient');
    }
}

//| Owned equipment (tools that do not require storage)

async function adjustOwned(uuid: string, amount: number): Promise<void> {
    const formData = new FormData();
    formData.append('amount', String(amount));

    await postInventory(`${state.apiUrl}/equipment/${uuid}/owned`, formData);
}

//| Create / edit modals

export function openIngredientModal(uuid: string | null): void {
    const ingredient = uuid !== null ? state.inventory.ingredients.find((candidate) => candidate.uuid === uuid) ?? null : null;
    if (uuid !== null && ingredient === null) return;

    state.editing.ingredient = uuid;
    const form = document.getElementById('ingredient-create-form') as HTMLFormElement;
    form.reset();

    // Suggests the existing categories when entering the ingredient's category
    const categories = document.getElementById('ingredient-category-options') as HTMLDataListElement;
    categories.replaceChildren(...getIngredientCategories().map((category) => new Option(category)));
    fillParentSelect('ingredient', uuid);

    // Only set up once, as the form is reused
    const tags = form.elements.namedItem('tags') as HTMLInputElement;
    if (tags.dataset.suggesting !== 'true') {
        tags.dataset.suggesting = 'true';
        attachTagAutocomplete(tags, getTagCounts);
    }

    if (ingredient !== null) {
        setFormValues(form, {
            name:        ingredient.name,
            category:    ingredient.category ?? '',
            tags:        ingredient.tags.join(', '),
            expires_in:  String(ingredient.expires_in),
            size:        String(ingredient.size),
            quality:     String(ingredient.quality),
            difficulty:  String(ingredient.difficulty),
            parent_uuid: ingredient.parent_uuid ?? '',
        });
    }

    setModalMode('ingredient', TYPE_LABELS.ingredient, ingredient !== null);
    openModal('ingredient-create-modal');
}

export function openEquipmentModal(uuid: string | null): void {
    const equipment = uuid !== null ? state.inventory.equipment.find((candidate) => candidate.uuid === uuid) ?? null : null;
    if (uuid !== null && equipment === null) return;

    state.editing.equipment = uuid;
    const form = document.getElementById('equipment-create-form') as HTMLFormElement;
    form.reset();
    fillParentSelect('equipment', uuid);

    if (equipment !== null) {
        setFormValues(form, {
            name:          equipment.name,
            category:      equipment.category,
            description:   equipment.description ?? '',
            size:          String(equipment.size ?? ''),
            cleaning_time: String(equipment.cleaning_time ?? ''),
            quality_bonus: String(equipment.quality_bonus ?? ''),
            quality_multiplier: String(equipment.quality_multiplier ?? ''),
            conversion_rate: String(equipment.conversion_rate ?? ''),
            parent_uuid:   equipment.parent_uuid ?? '',
            ...(equipment.modifier_from !== null ? {modifier_from: equipment.modifier_from, modifier_to: equipment.modifier_to ?? ''} : {}),
        });
        // The checkbox shares its name with a hidden fallback field, so namedItem would return a RadioNodeList instead
        (form.querySelector('input[name="requires_storage"][type="checkbox"]') as HTMLInputElement).checked = equipment.requires_storage;
    }

    changeEquipmentCategory();
    showBaseStats();
    setModalMode('equipment', TYPE_LABELS.equipment, equipment !== null);
    openModal('equipment-create-modal');
}

/** Shows what a cooker modifier converts only while the equipment is one */
export function changeEquipmentCategory(): void {
    const form = document.getElementById('equipment-create-form') as HTMLFormElement;
    const modifier = (form.elements.namedItem('category') as HTMLSelectElement).value === COOKER_MODIFIER_CATEGORY;
    document.getElementById('equipment-modifier-row')!.classList.toggle('hidden', !modifier);
}

/** Empties the stats when the equipment becomes a variant, so it takes them from its base, and fills them in again when it isn't */
export function changeEquipmentParent(): void {
    const form = document.getElementById('equipment-create-form') as HTMLFormElement;
    const variant = (form.elements.namedItem('parent_uuid') as HTMLSelectElement).value !== '';
    for (const [stat, value] of Object.entries(EQUIPMENT_STATS)) {
        const input = form.elements.namedItem(stat) as HTMLInputElement;
        if (variant) input.value = '';
        else if (input.value === '') input.value = String(value);
    }

    showBaseStats();
}

/** Gets the stats a variant of a type would take, which are its own where it has them and else those of its base */
function getBaseStats(type: EquipmentType): EquipmentBase {
    return {
        name:               type.name,
        size:               type.size ?? type.base!.size,
        cleaning_time:      type.cleaning_time ?? type.base!.cleaning_time,
        quality_bonus:      type.quality_bonus ?? type.base!.quality_bonus,
        quality_multiplier: type.quality_multiplier ?? type.base!.quality_multiplier,
        conversion_rate:    type.conversion_rate ?? type.base?.conversion_rate ?? EQUIPMENT_STATS.conversion_rate,
    };
}

/** Shows the stats of the base equipment to the right of each stat while the equipment is a variant, and requires them while it isn't */
function showBaseStats(): void {
    const form = document.getElementById('equipment-create-form') as HTMLFormElement;
    const parentUuid = (form.elements.namedItem('parent_uuid') as HTMLSelectElement).value;
    const parent = state.inventory.equipment.find((type) => type.uuid === parentUuid) ?? null;
    const base = parent !== null ? getBaseStats(parent) : null;

    for (const stat of Object.keys(EQUIPMENT_STATS) as (keyof typeof EQUIPMENT_STATS)[]) {
        const hint = form.querySelector(`[data-base-stat="${stat}"]`) as HTMLElement;
        hint.textContent = base !== null ? `Base: ${base[stat]}` : '';
        hint.classList.toggle('hidden', base === null);
    }

    (form.elements.namedItem('size') as HTMLInputElement).required = base === null;
    (form.elements.namedItem('cleaning_time') as HTMLInputElement).required = base === null;
}

/** Offers the other types of the same kind as what a type can be a variant of, as nothing can be a variant of itself */
function fillParentSelect(itemType: ItemType, excludeUuid: string | null): void {
    const types: (IngredientType | EquipmentType)[] = itemType === 'ingredient' ? state.inventory.ingredients : state.inventory.equipment;
    const select = document.getElementById(`${itemType}-parent-select`) as HTMLSelectElement;
    select.replaceChildren(new Option('None', ''), ...types
        .filter((type) => type.uuid !== excludeUuid)
        .map((type) => new Option(type.name, type.uuid)));
}

export async function createIngredient(): Promise<void> {
    await saveItemType('ingredient', document.getElementById('ingredient-create-form') as HTMLFormElement, ['icon']);
}

export async function createEquipment(): Promise<void> {
    await saveItemType('equipment', document.getElementById('equipment-create-form') as HTMLFormElement);
}

async function saveItemType(itemType: ItemType, form: HTMLFormElement, fileFields: string[] = []): Promise<void> {
    const creating = state.editing[itemType] === null;

    const response = await saveTypeForm(itemType, form, fileFields);
    if (response !== null && creating) {
        // Offer to add the new type straight away, as that is almost always the next step
        openAddModal(itemType, response.uuid);
    }
}
