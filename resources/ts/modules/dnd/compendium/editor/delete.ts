import {closeModal, openModal} from "../../../../components/modal";
import {getCreature, postCompendium, state} from "./state";
import {cancelSave, selectCreature} from "./sheet";

/** Deleting creatures, which is done from their row in the sidebar */

/** The uuid of the creature the delete modal is open for */
let pendingDelete: string | null = null;

export function openDeleteModal(uuid: string): void {
    const creature = getCreature(uuid);
    if (creature === null) return;

    pendingDelete = uuid;
    document.getElementById('creature-delete-name')!.textContent = creature.name;
    openModal('creature-delete-modal');
}

export async function deleteCreature(): Promise<void> {
    const uuid = pendingDelete;
    if (uuid === null) return;

    pendingDelete = null;
    closeModal('creature-delete-modal');

    // Changes waiting to be saved are for the open creature, so only drop them when it is the one deleted
    if (uuid === state.selected) {
        cancelSave();
        await selectCreature(null);
    }
    await postCompendium(`${state.apiUrl}/creature/${uuid}/delete`);
}
