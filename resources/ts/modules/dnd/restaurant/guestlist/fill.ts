import {closeModal, openModal} from "../../../../components/modal";
import {cloneTemplate} from "../dom";
import {PHASES} from "../phases";
import {setField} from "../shared";
import {postGuestlist, state, SuggestedGuest} from "./state";

/** Filling a day with random guests: the range of customers per phase, and the suggestion that is confirmed and edited */

/** The most customers that can arrive together as one random guest */
const MAX_QUANTITY = 20;

/** Opens the modal to pick how many customers to suggest for each phase */
export function openFillModal(): void {
    openModal('fill-modal');
}

/** Asks for random guests to fill the shown day with, and opens them to be confirmed */
export async function suggestFill(): Promise<void> {
    const form = document.getElementById('fill-form') as HTMLFormElement;
    if (!form.reportValidity()) return;

    const values = Object.fromEntries(new FormData(form).entries());
    const ranges = Object.fromEntries(PHASES.map((phase) => [phase.value, {
        min: Number(values[`${phase.value}_min`]),
        max: Number(values[`${phase.value}_max`]),
    }]));
    if (PHASES.some((phase) => ranges[phase.value].min > ranges[phase.value].max)) {
        alert('A minimum cannot be more than its maximum');
        return;
    }

    const data = await postGuestlist('/fill/suggest', {ranges});
    if (data === null) return;

    state.suggestion = data.suggestion;
    closeModal('fill-modal');
    renderSuggestion();
    openModal('fill-review-modal');
}

/** Lists the suggested guests, ordered by phase, each of which can be changed or removed */
export function renderSuggestion(): void {
    const order = (guest: SuggestedGuest) => PHASES.findIndex((phase) => phase.value === guest.phase);
    state.suggestion.sort((a, b) => order(a) - order(b));

    const list = document.getElementById('fill-entries') as HTMLElement;
    list.replaceChildren(...state.suggestion.map((guest) => renderSuggestedGuest(guest)));

    const customers = state.suggestion.reduce((total, guest) => total + guest.quantity, 0);
    document.getElementById('fill-summary')!.textContent = `${customers} customer${customers === 1 ? '' : 's'} in ${state.suggestion.length} guest${state.suggestion.length === 1 ? '' : 's'}`;
    document.getElementById('fill-empty')!.classList.toggle('hidden', state.suggestion.length > 0);

    const preset = document.getElementById('fill-preset') as HTMLSelectElement;
    if (preset.options.length === 0 || preset.options.length !== state.guestlist.presets.length) {
        preset.replaceChildren(...state.guestlist.presets.map((entry) => new Option(entry.name, entry.uuid)));
    }
    const phase = document.getElementById('fill-phase') as HTMLSelectElement;
    if (phase.options.length === 0) phase.append(...PHASES.map((entry) => new Option(entry.label, entry.value)));
}

/**
 * Builds the row of a suggested guest
 * @param guest The suggested guest
 * @return The row, with its phase, quantity and a button to remove it
 */
function renderSuggestedGuest(guest: SuggestedGuest): HTMLElement {
    const row = cloneTemplate('fill-entry-template');
    setField(row, 'name', state.guestlist.presets.find((preset) => preset.uuid === guest.preset_uuid)!.name);
    setField(row, 'quantity', String(guest.quantity));

    const phase = row.querySelector('[data-field="phase"]') as HTMLSelectElement;
    phase.append(...PHASES.map((entry) => new Option(entry.label, entry.value)));
    phase.value = guest.phase;
    phase.addEventListener('change', () => {
        guest.phase = phase.value;
        renderSuggestion();
    });

    row.querySelector('[data-action="decrease-guest"]')!.addEventListener('click', () => setSuggestedQuantity(guest, -1));
    row.querySelector('[data-action="increase-guest"]')!.addEventListener('click', () => setSuggestedQuantity(guest, 1));
    row.querySelector('[data-action="remove-guest"]')!.addEventListener('click', () => {
        state.suggestion.splice(state.suggestion.indexOf(guest), 1);
        renderSuggestion();
    });
    return row;
}

/**
 * Changes how many customers arrive together as a suggested guest
 * @param guest The suggested guest
 * @param change How much to add to the quantity, which stays between 1 and the most there can be
 */
function setSuggestedQuantity(guest: SuggestedGuest, change: number): void {
    guest.quantity = Math.min(MAX_QUANTITY, Math.max(1, guest.quantity + change));
    renderSuggestion();
}

/** Adds the preset and phase picked at the bottom of the review to the suggestion */
export function addSuggestedGuest(): void {
    const preset = document.getElementById('fill-preset') as HTMLSelectElement;
    const phase = document.getElementById('fill-phase') as HTMLSelectElement;
    if (preset.value === '') return;

    state.suggestion.push({phase: phase.value, preset_uuid: preset.value, quantity: 1});
    renderSuggestion();
}

/** Goes back to pick the ranges again, dropping the suggestion */
export function backToFill(): void {
    closeModal('fill-review-modal');
    openFillModal();
}

/** Adds the guests of the suggestion to the shown day */
export async function confirmFill(): Promise<void> {
    if (state.suggestion.length > 0 && await postGuestlist('/fill', {entries: state.suggestion}) === null) return;

    state.suggestion = [];
    closeModal('fill-review-modal');
}
