import {openModal} from "../../../../components/modal";
import {setField} from "../shared";
import {setFormValues, setModalMode} from "../dom";
import {state} from "./inventory";
import {createListRow, hideRowActions, saveTypeForm} from "./sidebar";
import {TYPE_LABELS} from "./types";

/** Cookers are what meals are cooked in, each of a type such as a stove or an oven */

/** Renders the sidebar rows for cookers, returning how many cookers exist before filtering */
export function renderCookerRows(list: HTMLElement, search: string): number {
    const matches = state.inventory.cookers.filter((cooker) => `${cooker.name} ${cooker.type_label}`.toLowerCase().includes(search));

    for (const cooker of matches) {
        const row = createListRow();
        setField(row, 'name', cooker.name);
        setField(row, 'stored', `${cooker.type_label} x${cooker.amount}`);
        row.title = cooker.description ?? cooker.name;

        // Cookers are never stored, so they are only opened to edit their amount along with the rest
        hideRowActions(row, 'add', 'remove');
        row.querySelector('[data-action="edit"]')!.addEventListener('click', () => openCookerModal(cooker.uuid));

        list.appendChild(row);
    }

    return state.inventory.cookers.length;
}

export function openCookerModal(uuid: string | null): void {
    const cooker = uuid !== null ? state.inventory.cookers.find((candidate) => candidate.uuid === uuid) ?? null : null;
    if (uuid !== null && cooker === null) return;

    state.editing.cooker = uuid;
    const form = document.getElementById('cooker-form') as HTMLFormElement;
    form.reset();

    if (cooker !== null) {
        setFormValues(form, {
            name:               cooker.name,
            type:               cooker.type,
            description:        cooker.description ?? '',
            amount:             String(cooker.amount),
            multiplier:         String(cooker.multiplier),
            quality_bonus:      String(cooker.quality_bonus),
            quality_multiplier: String(cooker.quality_multiplier),
        });
    }

    setModalMode('cooker', TYPE_LABELS.cooker, cooker !== null);
    openModal('cooker-modal');
}

export async function saveCooker(): Promise<void> {
    await saveTypeForm('cooker', document.getElementById('cooker-form') as HTMLFormElement);
}
