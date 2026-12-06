import {createTextElement} from "./elements";

/** The larger, more readable tooltip shown when hovering over a meal or plate, which follows the pointer */

/** A line of a tooltip, such as what a stage added to a quality, with what it came from underneath */
export interface TooltipLine {
    text: string;
    detail: string | null;
}

/** What a tooltip shows: a title, labelled rows and a list of lines such as a quality breakdown */
export interface TooltipContent {
    title: string;
    rows: [string, string][];
    lines: TooltipLine[];
}

/** The distance in pixels between the pointer and the tooltip */
const POINTER_OFFSET = 16;

/** The content of each element that has a tooltip, which goes away together with an element that is rendered anew */
const contents = new WeakMap<HTMLElement, TooltipContent>();

let tooltip: HTMLElement | null = null;
let shownFor: HTMLElement | null = null;

/** Gives an element a tooltip that shows when hovering over it */
export function setTooltip(element: HTMLElement, content: TooltipContent): void {
    contents.set(element, content);
    element.dataset.tooltip = '';
}

/** Listens for the pointer on the whole page, so tooltips need no listeners of their own and never get stuck */
export function setupTooltips(): void {
    document.addEventListener('mousemove', (event) => {
        const anchor = (event.target as HTMLElement | null)?.closest<HTMLElement>('[data-tooltip]') ?? null;
        const content = anchor !== null ? contents.get(anchor) : undefined;
        if (anchor === null || content === undefined) {
            hideTooltip();
            return;
        }

        showTooltip(anchor, content);
        positionTooltip(event.clientX, event.clientY);
    });
    document.addEventListener('mouseleave', hideTooltip);
    document.addEventListener('dragstart', hideTooltip);
    document.addEventListener('click', hideTooltip);
}

function showTooltip(anchor: HTMLElement, content: TooltipContent): void {
    tooltip ??= document.body.appendChild(createTextElement('div', 'kitchen-tooltip', ''));

    // Rebuilt only when the pointer moves to another element, as the state refreshing renders new ones
    if (shownFor !== anchor) {
        shownFor = anchor;
        tooltip.replaceChildren(createTextElement('div', 'kitchen-tooltip-title', content.title));
        for (const [label, value] of content.rows) {
            const row = createTextElement('div', 'kitchen-tooltip-row', '');
            row.append(createTextElement('span', 'kitchen-tooltip-label', label), createTextElement('span', '', value));
            tooltip.appendChild(row);
        }
        for (const line of content.lines) {
            const entry = createTextElement('div', 'kitchen-tooltip-line', line.text);
            if (line.detail !== null) entry.appendChild(createTextElement('div', 'kitchen-tooltip-detail', line.detail));
            tooltip.appendChild(entry);
        }
    }
    tooltip.classList.remove('hidden');
}

function hideTooltip(): void {
    shownFor = null;
    tooltip?.classList.add('hidden');
}

/** Places the tooltip next to the pointer, on the other side of it when it would run off the screen */
function positionTooltip(x: number, y: number): void {
    if (tooltip === null) return;

    const left = x + POINTER_OFFSET + tooltip.offsetWidth > window.innerWidth ? x - POINTER_OFFSET - tooltip.offsetWidth : x + POINTER_OFFSET;
    const top = y + POINTER_OFFSET + tooltip.offsetHeight > window.innerHeight ? y - POINTER_OFFSET - tooltip.offsetHeight : y + POINTER_OFFSET;
    tooltip.style.left = `${Math.max(0, left)}px`;
    tooltip.style.top = `${Math.max(0, top)}px`;
}
