import {closeModal, openModal} from "../../../../components/modal";
import {describeQualityStages} from "./breakdown";
import {getDraggedStack, setupPlateDrag, setupStackDrag} from "./drag";
import {createSpan, createTextElement, formatMinutes} from "./elements";
import {describeAge, describeAgeRows} from "./meals";
import {toggleMenu} from "./menu";
import {isPlayer, mayWaitAny, post, postParameters} from "./state";
import {setTooltip} from "./tooltip";
import {Order, Plate, PlateStatus} from "./types";

/** The plated portions of the serving area, stacked per recipe, and bringing stacks to a table */

/** The name each status of a plate is shown with */
const STATUS_LABELS: Record<PlateStatus, string> = {
    plating: 'Plating',
    ready: 'Ready',
    planned: 'Planned',
    serving: 'Serving',
};

/** What the border of a plate is counting down to */
type PlatePhase = 'fresh' | 'hot' | 'cold' | 'old';

/** The recipes whose stack is open, which stays so when the kitchen is drawn again */
const openStacks = new Set<string>();

/** The stack being picked from, the table it goes to and how many plates that table waits for */
let picking: {plates: Plate[], table: string, wanted: number} | null = null;
const picked = new Set<string>();

//| Stacks

/** Draws the plates as one stack per recipe, or as a plain plate for a recipe with only one */
export function createPlateStacks(plates: Plate[]): HTMLElement {
    const list = document.createElement('div');
    list.className = 'kitchen-plates';

    const recipes = new Map<string, Plate[]>();
    for (const plate of plates) {
        recipes.set(plate.recipe_uuid, [...(recipes.get(plate.recipe_uuid) ?? []), plate]);
    }

    for (const stack of recipes.values()) {
        list.appendChild(stack.length > 1 ? createStack(stack) : createPlateChip(stack[0]));
    }

    return list;
}

function createStack(plates: Plate[]): HTMLElement {
    const recipe = plates[0].recipe_uuid;
    const stack = document.createElement('div');
    stack.className = 'plate-stack';
    stack.classList.toggle('open', openStacks.has(recipe));

    const head = document.createElement('div');
    head.className = 'inventory-item kitchen-plate plate-stack-head';
    head.classList.toggle('plate-plating', plates.every((plate) => plate.status === 'plating'));
    head.append(createSpan(plates[0].name, 'plate-name'), createSpan(`×${plates.length}`, 'plate-count'), createSpan(describeQuality(plates), 'plate-quality'));
    setPlateTimer(head, plates);
    head.addEventListener('click', () => {
        openStacks.has(recipe) ? openStacks.delete(recipe) : openStacks.add(recipe);
        stack.classList.toggle('open', openStacks.has(recipe));
    });

    // Dragging the stack to a table asks which plates to bring when it has more than the table wants
    const free = plates.filter(isFree);
    if (free.length > 0 && mayWaitAny()) setupStackDrag(head, free);

    const list = document.createElement('div');
    list.className = 'plate-stack-list';
    list.append(...plates.map(createPlateChip));

    stack.append(head, list);

    return stack;
}

/** Describes the quality of the plates as one number or as the range they are in, such as "Q10-13" */
function describeQuality(plates: Plate[]): string {
    const qualities = plates.map((plate) => plate.quality).filter((quality): quality is number => quality !== null);
    if (qualities.length === 0) return '';

    const lowest = Math.min(...qualities);
    const highest = Math.max(...qualities);

    return lowest === highest ? `Q${lowest}` : `Q${lowest}-${highest}`;
}

//| Plates

/** Describes what is happening to a plate, with the time left while it is being plated */
function describeStatus(plate: Plate): string {
    if (plate.status !== 'plating' || plate.plating_minutes_left === null) return STATUS_LABELS[plate.status];

    return `${STATUS_LABELS[plate.status]}, ${formatMinutes(plate.plating_minutes_left)} left`;
}

/** Whether a plate is not set aside for a table yet, so it can still be brought to one */
function isFree(plate: Plate): boolean {
    return plate.status === 'plating' || plate.status === 'ready';
}

function createPlateChip(plate: Plate): HTMLElement {
    const label = `${plate.name}, ${STATUS_LABELS[plate.status].toLowerCase()}`;
    const chip = document.createElement('div');
    chip.className = 'inventory-item kitchen-plate';
    chip.classList.toggle('plate-plating', plate.status === 'plating');
    chip.classList.toggle('spoiled', plate.spoiled);
    chip.classList.toggle('old', plate.old);
    chip.append(
        createSpan(plate.name, 'plate-name'),
        createSpan(plate.quality !== null ? `Q${plate.quality}` : '', 'plate-quality'),
        createSpan(plate.spoiled ? 'Spoiled' : describeStatus(plate), `plate-status plate-status-${plate.status}`),
    );
    setPlateTimer(chip, [plate]);
    setTooltip(chip, {
        title: label,
        rows: [['Quality', plate.quality !== null ? `Q${plate.quality}` : 'Not rolled'], ...describeAgeRows(plate)],
        lines: describeQualityStages(plate.quality_stages ?? {}).map((text) => ({text, detail: null})),
    });

    // Plates are brought to tables by their waiters, so players bring them to the tables their employees wait. A plate
    // can be brought while it is still being plated
    if (isFree(plate) && mayWaitAny()) setupPlateDrag(chip, plate);

    // Scrapping a plate is up to whoever runs the service
    if (!isPlayer() && isFree(plate)) {
        chip.addEventListener('click', () => toggleMenu(chip, label, (option) => {
            option('Scrap plate', () => post(`/plate/${plate.uuid}/scrap`));
        }));
    }

    return chip;
}

//| Border timer

/**
 * Works out what the border of a plate counts down: its fresh time, then its heat or cold, then the time until it is old
 * @param plate The plate
 * @return The phase it is in and how much of it is left from 0 to 1, or null when there is nothing left to count down
 */
function getTimer(plate: Plate): {phase: PlatePhase, left: number} | null {
    if (plate.spoiled || plate.status === 'plating') return null;
    if (plate.freshness > 0) return {phase: 'fresh', left: plate.freshness};
    if (plate.temperature !== null && !plate.lukewarm && (plate.heat ?? 0) > 0) return {phase: plate.temperature, left: plate.heat ?? 0};
    if (plate.old || plate.old_in_minutes === null || plate.servable_minutes <= 0) return null;

    return {phase: 'old', left: Math.min(1, plate.old_in_minutes / plate.servable_minutes)};
}

/** Has the border of an element tick down for the plate closest to its next change */
function setPlateTimer(element: HTMLElement, plates: Plate[]): void {
    const timers = plates.map(getTimer).filter((timer) => timer !== null);
    if (timers.length === 0) return;

    const timer = timers.reduce((first, second) => second.left < first.left ? second : first);
    element.dataset.phase = timer.phase;
    element.style.setProperty('--plate-left', `${Math.round(timer.left * 100)}%`);
}

//| Serving a stack

/** Counts the portions of a recipe that open orders still wait for, without a plate on its way yet */
function countWanted(orders: Order[], recipeUuid: string): number {
    return orders.filter((order) => order.status === 'open')
        .reduce((total, order) => total + order.items.filter((item) => !item.served && !item.on_the_way && item.recipe_uuid === recipeUuid).length, 0);
}

/** Whether the dragged stack has portions the orders are waiting for */
export function acceptsStack(orders: Order[]): boolean {
    const stack = getDraggedStack();
    return stack !== null && countWanted(orders, stack[0].recipe_uuid) > 0;
}

/**
 * Brings the dragged stack to a table. A stack that is no bigger than what the table waits for goes whole, and
 * otherwise the plates to bring are picked
 * @param tableUuid The table
 * @param orders The orders of the table
 */
export function serveStack(tableUuid: string, orders: Order[]): void {
    const stack = getDraggedStack();
    if (stack === null) return;

    const wanted = countWanted(orders, stack[0].recipe_uuid);
    if (stack.length <= wanted) {
        deliver(tableUuid, stack.map((plate) => plate.uuid));
        return;
    }

    picking = {plates: stack, table: tableUuid, wanted};
    picked.clear();
    drawPicker();
    openModal('plate-pick-modal');
}

/** Lists the plates of the stack to click on, up to as many as the table waits for */
function drawPicker(): void {
    if (picking === null) return;

    const {plates, wanted} = picking;
    document.getElementById('plate-pick-text')!.textContent = `Pick the ${plates[0].name} to bring, ${picked.size} of ${wanted}`;
    (document.getElementById('plate-pick-confirm') as HTMLButtonElement).disabled = picked.size === 0;

    document.getElementById('plate-pick-list')!.replaceChildren(...plates.map((plate) => {
        const chip = createTextElement('button', 'inventory-item kitchen-plate plate-pick', '');
        chip.type = 'button';
        chip.classList.toggle('selected', picked.has(plate.uuid));
        chip.append(createSpan(plate.quality !== null ? `Q${plate.quality}` : '', 'plate-quality'), createSpan(plate.status === 'plating' ? 'Plating' : describeAge(plate).join(' · '), 'plate-status'));
        chip.addEventListener('click', () => {
            if (picked.has(plate.uuid)) {
                picked.delete(plate.uuid);
            } else if (picked.size < wanted) {
                picked.add(plate.uuid);
            }
            drawPicker();
        });

        return chip;
    }));
}

export function confirmPlatePick(): void {
    if (picking === null || picked.size === 0) return;

    const table = picking.table;
    const uuids = [...picked];
    picking = null;
    closeModal('plate-pick-modal');

    deliver(table, uuids);
}

/** Brings plates to a table one after the other, announcing only the last */
async function deliver(tableUuid: string, uuids: string[]): Promise<void> {
    for (const [index, uuid] of uuids.entries()) {
        const last = index === uuids.length - 1;
        if (!await postParameters(`/plate/${uuid}/deliver`, {table_uuid: tableUuid}, last, !last)) return;
    }
}
