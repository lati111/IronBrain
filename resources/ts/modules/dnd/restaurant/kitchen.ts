import {describeSpeedBonus, formatMoney, setField, setupDropTarget} from "./shared";
import {describeQualityStages} from "./kitchen/breakdown";
import {getDraggedMeal, MEAL_MIME, setupBoostTarget, setupPlateDrag} from "./kitchen/drag";
import {
    addAction, cloneTemplate, createNote, createProgressBar, createSpan, describeJobTimer, formatMinutes, makeReadOnly,
} from "./kitchen/elements";
import {renderEquipment} from "./kitchen/equipment";
import {chooseCookingEquipment, reheatMeal} from "./kitchen/meal-planning";
import {createMealCard, describeAge, describeAgeRows} from "./kitchen/meals";
import {closeMealMenu, onRightClick, setupMealMenuClosing, toggleMenu} from "./kitchen/menu";
import {openPrioritizeMenu} from "./kitchen/prioritize";
import {askForQuality} from "./kitchen/quality";
import {renderStaff, setupStaffDropTargets} from "./kitchen/staff";
import {setTooltip, setupTooltips} from "./kitchen/tooltip";
import {
    getServiceState, isPlayer, loadServiceState, mayWaitAny, mayWorkAt, onServiceState, post, postParameters, startRefreshing,
} from "./kitchen/state";
import {Meal, Plate, ServiceEvent, ServiceState, WorkJob, WorkStationCode} from "./kitchen/types";

/** The service clock and the kitchen of the service page */

//| Initialisation

export async function initKitchen(url: string): Promise<void> {
    // Added before anything else listens, so the kitchen is shown first whenever the state changes
    onServiceState(renderKitchen);
    setupMealMenuClosing();
    setupTooltips();
    setupSkipMenuClosing();

    // Done meals can be taken out of their cooker by dropping them in the serving area, by the cooks
    setupDropTarget(document.getElementById('kitchen-serving') as HTMLElement, MEAL_MIME, (uuid) => {
        post(`/meal/${uuid}/serve`);
    }, () => mayWorkAt('cooking') && getDraggedMeal()?.status === 'done');

    // A boost on an area is dropped on the area itself
    setupBoostTarget(document.getElementById('kitchen-prep-area') as HTMLElement, 'prep_area', {area: 'prep'});
    setupBoostTarget(document.getElementById('kitchen-cooking-area') as HTMLElement, 'cooking_area', {area: 'cooking'});
    setupBoostTarget(document.getElementById('kitchen-cleaning-area') as HTMLElement, 'cleaning_area', {area: 'cleaning'});

    setupStaffDropTargets();

    await loadServiceState(url);
    startRefreshing();
}

function renderKitchen(): void {
    // The meal cards are rebuilt, so a menu open for one would point at a card that no longer exists
    closeMealMenu();
    renderClock();
    renderAreaButtons();
    renderActiveBoosts();
    renderCookers();
    renderPreparation();
    renderServing();
    renderEquipment();
    renderStaff();
    renderStationProgress();
    askForQuality();
}

function getState(): ServiceState {
    return getServiceState()!;
}

//| Boosts

/** Shows the boosts active now, each with what it is on and how long it has left */
function renderActiveBoosts(): void {
    const container = document.getElementById('kitchen-boosts') as HTMLElement;
    container.replaceChildren();

    for (const boost of getState().active_boosts) {
        const chip = document.createElement('span');
        chip.className = 'kitchen-boost';
        chip.textContent = `${boost.name} · ${boost.target_name} · ${formatMinutes(boost.minutes_left)}`;
        chip.title = `${describeSpeedBonus(boost.speed_bonus)} on ${boost.target_name} for another ${formatMinutes(boost.minutes_left)}`;

        // Whoever runs the service can stop a boost early
        if (!isPlayer()) {
            const cancel = document.createElement('button');
            cancel.type = 'button';
            cancel.className = 'kitchen-boost-cancel';
            cancel.textContent = '×';
            cancel.title = `Cancel ${boost.name}`;
            cancel.addEventListener('click', () => post(`/boost/active/${boost.uuid}/cancel`));
            chip.appendChild(cancel);
        }

        container.appendChild(chip);
    }

    container.classList.toggle('hidden', getState().active_boosts.length === 0);
}

//| Areas

/** Players plan meals while one of their employees works in prep, and clean everything while one cleans */
function renderAreaButtons(): void {
    document.getElementById('kitchen-plan-meal')!.classList.toggle('hidden', !mayWorkAt('prep'));
    document.getElementById('kitchen-clean-all')!.classList.toggle('hidden', !mayWorkAt('cleaning'));
}

//| Clock

function renderClock(): void {
    const clock = getState().clock;
    const input = document.getElementById('service-time') as HTMLInputElement;
    input.value = clock.time;
    input.disabled = isPlayer();

    const date = new Date(`${clock.date}T00:00:00`);
    document.getElementById('service-date')!.textContent = date.toLocaleDateString(undefined, {day: 'numeric', month: 'long', year: 'numeric'});
    document.getElementById('service-shift-total')!.textContent = formatMoney(clock.shift_total);
    renderSkipMenu();
}

async function advanceTime(minutes: number): Promise<void> {
    await postParameters('/time', {advance: String(minutes)}, false);
}

/** Lists the events that can be skipped to, and tells the button what the closest one is */
function renderSkipMenu(): void {
    const next = document.getElementById('skip-next');
    if (next === null) return;

    const events = getState().events;
    next.title = events.length > 0 ? `Skips to ${events[0].label} at ${events[0].at}` : 'Nothing is about to happen';
    (next as HTMLButtonElement).disabled = events.length === 0;
    (document.getElementById('skip-toggle') as HTMLButtonElement).disabled = events.length === 0;

    const menu = document.getElementById('skip-menu') as HTMLElement;
    menu.replaceChildren(...events.map(createSkipOption));
    if (events.length === 0) menu.classList.add('hidden');
}

/** Creates the entry of an event in the list, which skips to it when clicked */
function createSkipOption(event: ServiceEvent): HTMLElement {
    const option = document.createElement('li');
    const button = document.createElement('button');
    button.className = 'skip-menu-option interactive';
    button.type = 'button';
    button.append(createSpan(event.label, ''), createSpan(event.at, 'text-gray-500'));
    button.addEventListener('click', () => skipTo(event));
    option.appendChild(button);
    return option;
}

/** Moves the clock forward to an event */
async function skipTo(event: ServiceEvent): Promise<void> {
    closeSkipMenu();
    await advanceTime(event.minutes);
}

/** Moves the clock forward to the closest event */
async function skipToNext(): Promise<void> {
    const next = getState().events[0];
    if (next !== undefined) await skipTo(next);
}

/** Closes the list of events when clicking elsewhere or pressing Escape */
function setupSkipMenuClosing(): void {
    document.addEventListener('click', (event) => {
        if ((event.target as HTMLElement).closest('#skip-menu, #skip-toggle') === null) closeSkipMenu();
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') closeSkipMenu();
    });
}

/** Hides the list of events to skip to */
function closeSkipMenu(): void {
    document.getElementById('skip-menu')?.classList.add('hidden');
}

/** Opens or closes the list of events to skip to */
function toggleSkipMenu(): void {
    document.getElementById('skip-menu')!.classList.toggle('hidden');
}

async function setServiceTime(time: string): Promise<void> {
    if (time === '' || time === getServiceState()?.clock.time) return;

    if (!await postParameters('/time', {time}, false)) {
        // Put the saved time back, so the field doesn't show a time that wasn't accepted
        renderClock();
    }
}

//| Cooking

function renderCookers(): void {
    const container = document.getElementById('kitchen-cookers') as HTMLElement;
    container.replaceChildren();

    for (const cooker of getState().cookers) {
        const meals = getState().meals.filter((meal) => meal.cooker_uuid === cooker.uuid);

        // A meal can still be in a slot the restaurant no longer has the equipment for, so that slot is shown too
        const slots = Math.max(cooker.slots, ...meals.map((meal) => meal.cooker_slot ?? 0));
        if (slots === 0) {
            container.appendChild(createNote(`${cooker.name}: none in stock`));
            continue;
        }

        for (let slot = 1; slot <= slots; slot++) {
            const meal = meals.find((candidate) => candidate.cooker_slot === slot) ?? null;
            container.appendChild(createCookerSlot(slots > 1 ? `${cooker.name} ${slot}` : cooker.name, cooker.uuid, slot, meal));
        }
    }

    if (getState().cookers.length === 0) {
        container.appendChild(createNote('No cookers yet'));
    }
}

function createCookerSlot(name: string, cookerUuid: string, slot: number, meal: Meal | null): HTMLElement {
    const element = cloneTemplate('cooker-slot-template');
    setField(element, 'name', name);

    if (meal !== null) {
        element.classList.add('occupied');
        element.querySelector('[data-meal]')!.appendChild(createMealCard(meal));
    }

    // Only empty cookers take a prepped meal to cook or a served one to reheat, put in by the cooks
    setupDropTarget(element, MEAL_MIME,
        (uuid) => getDraggedMeal()?.reheatable ? reheatMeal(uuid, cookerUuid, slot) : chooseCookingEquipment(uuid, cookerUuid, slot),
        () => meal === null && mayWorkAt('cooking') && (getDraggedMeal()?.status === 'prepped' || getDraggedMeal()?.reheatable === true));
    // A boost on equipment dropped here is on this one cooker only
    setupBoostTarget(element, 'cooker', {cooker_uuid: cookerUuid, cooker_slot: String(slot)});

    return element;
}

//| Preparation

function renderPreparation(): void {
    const container = document.getElementById('kitchen-preparation') as HTMLElement;
    const meals = getState().meals.filter((meal) => meal.status === 'planned' || meal.status === 'prepped');
    // Conversions are worked on in the prep area alongside the meals
    const conversions = getState().stations.prep.jobs.filter((job) => job.conversion !== null);

    container.replaceChildren(...meals.map(createMealCard), ...conversions.map(createConversionCard));

    if (meals.length === 0 && conversions.length === 0) {
        container.appendChild(createNote('No meals being prepared'));
    }
}

/** Shows a conversion being done in the prep area, which can be cancelled to get its ingredients back */
function createConversionCard(job: WorkJob): HTMLElement {
    const card = cloneTemplate('meal-card-template');
    const conversion = job.conversion!;
    const name = `${conversion.input_amount} ${conversion.input_name} → ${conversion.output_amount} ${conversion.output_name}`;

    setField(card, 'name', name);
    setField(card, 'timer', describeJobTimer(job.minutes_left));
    card.dataset.status = 'planned';
    card.dataset.queued = '';
    card.appendChild(createProgressBar(job.progress));
    addAction(card.querySelector('[data-actions]') as HTMLElement, 'Cancel', () => post(`/work/${job.uuid}/cancel`));
    onRightClick(card, () => openPrioritizeMenu(card, name, [job.uuid]));

    return isPlayer() ? makeReadOnly(card) : card;
}

//| Serving

function renderServing(): void {
    const container = document.getElementById('kitchen-serving') as HTMLElement;
    const meals = getState().meals.filter((meal) => meal.status === 'serving');
    const plates = getState().plates;
    container.replaceChildren(...meals.map(createMealCard));

    // Plated portions, ready to be dragged to a table that ordered them
    if (plates.length > 0) {
        const list = document.createElement('div');
        list.className = 'kitchen-plates';
        list.append(...plates.map(createPlateChip));
        container.appendChild(list);
    }

    if (meals.length === 0 && plates.length === 0) {
        container.appendChild(createNote('Nothing being served'));
    }
}

function createPlateChip(plate: Plate): HTMLElement {
    const chip = document.createElement('div');
    chip.className = 'inventory-item kitchen-plate';
    chip.classList.toggle('spoiled', plate.spoiled);
    chip.classList.toggle('old', plate.old);
    chip.textContent = describePlate(plate);
    setTooltip(chip, {
        title: `${plate.name}, plated`,
        rows: [['Quality', plate.quality !== null ? `Q${plate.quality}` : 'Not rolled'], ...describeAgeRows(plate)],
        lines: describeQualityStages(plate.quality_stages ?? {}).map((text) => ({text, detail: null})),
    });

    // Plates are brought to tables by their waiters, so players bring them to the tables their employees wait
    if (mayWaitAny()) {
        setupPlateDrag(chip, plate);
    }

    // Scrapping a plate is up to whoever runs the service
    if (!isPlayer()) {
        chip.addEventListener('click', () => toggleMenu(chip, `${plate.name}, plated`, (option) => {
            option('Scrap plate', () => post(`/plate/${plate.uuid}/scrap`));
        }));
    }

    return chip;
}

/** Describes a plated portion with its quality and how it has aged, such as "Stew · Q12 · fresh · hot" */
function describePlate(plate: Plate): string {
    const parts = [plate.name];
    if (plate.quality !== null) parts.push(`Q${plate.quality}`);
    if (plate.spoiled) {
        parts.push('spoiled');
    } else {
        parts.push(...describeAge(plate));
    }

    return parts.join(' · ');
}

//| Work areas

/** Fills the bars showing how far along the whole queue of the prep and cleaning areas is */
function renderStationProgress(): void {
    document.querySelectorAll<HTMLElement>('[data-station-progress]').forEach((bar) => {
        const progress = getState().stations[bar.dataset.stationProgress as WorkStationCode].progress;
        bar.classList.toggle('hidden', progress === null);
        (bar.firstElementChild as HTMLElement).style.width = `${Math.round((progress ?? 0) * 100)}%`;
        bar.title = progress !== null ? `${Math.round(progress * 100)}% of the queue done` : '';
    });
}

(<any>window).advanceTime    = advanceTime;
(<any>window).setServiceTime = setServiceTime;
(<any>window).skipToNext     = skipToNext;
(<any>window).toggleSkipMenu = toggleSkipMenu;
