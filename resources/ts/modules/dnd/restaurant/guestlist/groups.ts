import {cloneTemplate} from "../dom";
import {PHASES} from "../phases";
import {setField} from "../shared";
import {GUEST_MIME, setupGuestDrag, setupGuestDrop} from "./drag";
import {deletePreset, describeOrder, openGuestModal, openPresetModal, removeGuest} from "./guests";
import {Group, Guest, postGuestlist, state} from "./state";

/** The groups and individual guests of the guestlist, listed by phase, and the list of saved random guests */

//| Rendering

/** A group or individual guest in the list, with the phase it is listed under */
interface Entry {
    phase: string;
    element: HTMLElement;
}

/**
 * Sets up the dropdown to pick a phase, which is saved as soon as another one is picked
 * @param select The dropdown
 * @param phase The phase it starts on
 * @param path The path after the guestlist url that saves the phase
 */
function setupPhaseSelect(select: HTMLSelectElement, phase: string, path: string): void {
    select.replaceChildren(...PHASES.map((entry) => new Option(entry.label, entry.value)));
    select.value = phase;
    select.addEventListener('change', () => postGuestlist(path, {phase: select.value}));
}

/**
 * Changes how many customers a random guest arrives as, to no fewer than one
 * @param guest The random guest
 * @param change How much to add to their quantity
 */
async function setQuantity(guest: Guest, change: number): Promise<void> {
    const quantity = (guest.quantity ?? 1) + change;
    if (quantity < 1) return;

    await postGuestlist(`/guest/${guest.uuid}/edit`, {quantity});
}

/**
 * Builds the row of a guest, which can be dragged to a group
 * @param guest The guest
 * @return The row, with a phase dropdown when the guest is not in a group
 */
function renderGuest(guest: Guest): HTMLElement {
    const row = cloneTemplate('guest-template');
    setField(row, 'name', guest.random ? `${guest.name} (random)` : guest.name);
    setField(row, 'order', describeOrder(guest));
    setupGuestDrag(row, GUEST_MIME, guest.uuid);

    // Several random guests arrive together as a group, so only they have a quantity
    const quantity = row.querySelector('[data-field="quantity-control"]') as HTMLElement;
    quantity.classList.toggle('hidden', !guest.random);
    quantity.classList.toggle('flex', guest.random);
    setField(row, 'quantity', String(guest.quantity ?? 1));
    row.querySelector('[data-action="decrease-guest"]')!.addEventListener('click', () => setQuantity(guest, -1));
    row.querySelector('[data-action="increase-guest"]')!.addEventListener('click', () => setQuantity(guest, 1));

    // A random guest takes their order from the preset, so only a customer is edited here
    const edit = row.querySelector('[data-action="edit-guest"]') as HTMLElement;
    edit.classList.toggle('hidden', guest.random);
    edit.addEventListener('click', () => openGuestModal(guest.uuid));
    row.querySelector('[data-action="remove-guest"]')!.addEventListener('click', () => removeGuest(guest.uuid));

    // A guest in a group is listed under the phase of the group
    const phase = row.querySelector('[data-field="phase"]') as HTMLSelectElement;
    phase.classList.toggle('hidden', guest.group_uuid !== null);
    if (guest.group_uuid === null) {
        setupPhaseSelect(phase, guest.phase!, `/guest/${guest.uuid}/edit`);
        // Takes the shape of a group, so the dropdowns line up
        row.classList.add('guest-group', 'rounded', 'shadow', 'border', 'gray-border');
    }
    return row;
}

/**
 * Builds a line in a group without a guest, so the group always has two lines to hold its controls
 * @param hint Whether the line tells guests can be dragged in
 * @return The line
 */
function renderSpareRow(hint: boolean): HTMLElement {
    const row = cloneTemplate('guest-template');
    const name = row.querySelector('[data-field="name"]') as HTMLElement;
    name.className = 'text-sm text-gray-500';
    name.textContent = hint ? 'Drag customers here' : '';
    row.querySelectorAll('button, [data-field="order"], [data-field="phase"]').forEach((part) => part.classList.add('hidden'));
    return row;
}

/**
 * Builds the container of a group with its guests
 * @param group The group
 * @return The container, which takes dropped guests
 */
function renderGroup(group: Group): HTMLElement {
    const card = cloneTemplate('group-template');
    // Taken from the card before the guests are added, as their own phase dropdowns would be found first
    const phase = card.querySelector('[data-field="phase"]') as HTMLSelectElement;
    setupPhaseSelect(phase, group.phase, `/group/${group.uuid}/edit`);
    const remove = card.querySelector('[data-action="delete-group"]') as HTMLElement;
    remove.addEventListener('click', () => deleteGroup(group));

    // The dropdown sits in the last column of the first line, and the delete button in that of the second
    const rows = group.guests.map(renderGuest);
    while (rows.length < 2) rows.push(renderSpareRow(rows.length === group.guests.length));
    rows[0].querySelector('.guest-slot')!.append(phase);
    rows[1].querySelector('.guest-slot')!.append(remove);
    card.querySelector('[data-field="guests"]')!.replaceChildren(...rows);
    setupGuestDrop(card, group.uuid);
    return card;
}

/** Lists the groups and the guests that are in none under one another, ordered by phase */
export function renderGroups(): void {
    const entries: Entry[] = [
        ...state.guestlist.groups.map((group) => ({phase: group.phase, element: renderGroup(group)})),
        ...state.guestlist.unassigned.map((guest) => ({phase: guest.phase!, element: renderGuest(guest)})),
    ];
    const order = (entry: Entry) => PHASES.findIndex((phase) => phase.value === entry.phase);
    entries.sort((a, b) => order(a) - order(b));

    document.getElementById('guestlist-entries')!.replaceChildren(...entries.map((entry) => entry.element));
}

/** Lists the saved random guests */
export function renderPresets(): void {
    const list = document.getElementById('guestlist-presets') as HTMLElement;
    list.replaceChildren();

    for (const preset of state.guestlist.presets) {
        const row = cloneTemplate('guest-template');
        setField(row, 'name', preset.name);
        setField(row, 'order', describeOrder(preset));
        row.querySelector('[data-action="remove-guest"]')!.addEventListener('click', () => deletePreset(preset.uuid));
        // A preset is not on a day, so it has no phase
        row.querySelector('.guest-slot')!.classList.add('hidden');
        row.querySelector('[data-action="edit-guest"]')!.addEventListener('click', () => openPresetModal(preset.uuid));
        list.append(row);
    }

    document.getElementById('guestlist-presets-empty')!.classList.toggle('hidden', state.guestlist.presets.length > 0);

    const random = document.getElementById('random-preset') as HTMLSelectElement;
    random.replaceChildren(...state.guestlist.presets.map((preset) => new Option(preset.name, preset.uuid)));
    // Filled once, so the phase that was picked stays when the presets are listed again
    const phase = document.getElementById('random-phase') as HTMLSelectElement;
    if (phase.options.length === 0) phase.append(...PHASES.map((entry) => new Option(entry.label, entry.value)));
    phase.classList.toggle('hidden', state.guestlist.presets.length === 0);
    document.getElementById('random-add')!.classList.toggle('hidden', state.guestlist.presets.length === 0);
}

//| Groups

/** Adds an empty group to the shown day */
export async function createGroup(): Promise<void> {
    await postGuestlist('/group/create');
}

/**
 * Deletes a group, which leaves its guests on the day without a group
 * @param group The group
 */
async function deleteGroup(group: Group): Promise<void> {
    if (group.guests.length > 0 && !confirm('Delete this group? Its guests stay on the day')) return;

    await postGuestlist(`/group/${group.uuid}/delete`);
}
