/** The compendium page: a searchable list of creatures, and the statblock of the open one, edited in place */

import {getData} from "../../../main";
import {closeModal, init as initModals, openModal} from "../../../components/modal";
import {postCompendium, setCompendium, state} from "./editor/state";
import {renderSidebar, setupSidebarKeys} from "./editor/sidebar";
import {selectCreature, setupSheet} from "./editor/sheet";
import {deleteCreature} from "./editor/delete";
import {openTemplateModal, renderTemplateList, setupTemplateModal, startNewTemplate} from "./editor/templates";
import {openTraitModal, renderTraitList, setupTraitModal, startNewTrait} from "./editor/traits";
import {addDc, openDcModal, saveDcs} from "./editor/dcs";

//| Initialisation

async function init(): Promise<void> {
    const root = document.getElementById('compendium') as HTMLElement;
    state.apiUrl = root.dataset.apiUrl!;
    state.sizes = JSON.parse(root.dataset.sizes!);
    state.elements = JSON.parse(root.dataset.elements!);
    state.conditions = JSON.parse(root.dataset.conditions!);
    state.reactionTriggers = JSON.parse(root.dataset.reactionTriggers!);
    state.variables = JSON.parse(root.dataset.variables!);
    // The open creature is kept in the url, so reloading or sharing the page opens it again
    state.selected = new URLSearchParams(window.location.search).get('creature');

    initModals();
    setupSheet();
    setupSidebarKeys();
    setupTemplateModal();
    setupTraitModal();

    const response = await getData(state.apiUrl);
    setCompendium(response.data);
}

//| Creatures

function openCreateModal(): void {
    (document.getElementById('creature-create-form') as HTMLFormElement).reset();
    openModal('creature-create-modal');
    (document.querySelector('#creature-create-form input[name="name"]') as HTMLInputElement).focus();
}

async function createCreature(): Promise<void> {
    const form = document.getElementById('creature-create-form') as HTMLFormElement;
    if (!form.reportValidity()) return;

    const data = await postCompendium(`${state.apiUrl}/creature/create`, new FormData(form));
    if (data === null) return;

    closeModal('creature-create-modal');
    await selectCreature(data.uuid);
}

(<any>window).init               = init;
(<any>window).renderSidebar      = renderSidebar;
(<any>window).openCreateModal    = openCreateModal;
(<any>window).createCreature     = createCreature;
(<any>window).deleteCreature     = deleteCreature;
(<any>window).renderTemplateList = renderTemplateList;
(<any>window).startNewTemplate   = startNewTemplate;
(<any>window).openTemplateModal  = openTemplateModal;
(<any>window).renderTraitList    = renderTraitList;
(<any>window).startNewTrait      = startNewTrait;
(<any>window).openTraitModal     = openTraitModal;
(<any>window).openDcModal        = openDcModal;
(<any>window).addDc              = addDc;
(<any>window).saveDcs            = saveDcs;
(<any>window).openModal          = openModal;
(<any>window).closeModal         = closeModal;
