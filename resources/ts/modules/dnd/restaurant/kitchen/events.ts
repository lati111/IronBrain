import {getServiceState} from "./state";
import {cloneTemplate} from "./elements";
import {renderSidebarList} from "./sidebar";
import {LogEvent} from "./types";

/** The event log in the sidebar, and the notifications for what happens while it isn't in view */

/** How long a new entry is highlighted for, in milliseconds */
const HIGHLIGHT_TIME = 1000;
/** How many notifications are shown at once, newest first */
const MAX_NOTIFICATIONS = 6;
const DISMISSED_KEY = 'dnd-restaurant-dismissed-events';

/** The events that were listed before, so only the ones that come after are highlighted. Null until the first state */
let seen: Set<string> | null = null;
const dismissed = new Set<string>(JSON.parse(sessionStorage.getItem(DISMISSED_KEY) ?? '[]'));
let openEvent: (event: LogEvent) => void = () => {};
let showEvents: () => void = () => {};
let eventsVisible: () => boolean = () => false;

/**
 * Sets up the log
 * @param open Opens what an event was about
 * @param show Brings the log into view, expanding the sidebar and switching to its tab
 * @param visible Whether the log is in view right now
 */
export function initEvents(open: (event: LogEvent) => void, show: () => void, visible: () => boolean): void {
    openEvent = open;
    showEvents = show;
    eventsVisible = visible;
}

/** Lists the events in the sidebar, highlighting the ones that weren't there the last time */
export function renderEventLog(): void {
    const log = getServiceState()?.log ?? [];
    const previous = seen;
    renderSidebarList(log, (event) => event.label, 'Nothing has happened yet', (row, event) => {
        row.classList.add('clickable');
        row.dataset.event = event.uuid;
        row.querySelector('small')!.textContent = event.time;
        row.querySelector('[data-action="add"]')!.remove();
        row.addEventListener('click', () => openEvent(event));

        if (previous === null || previous.has(event.uuid)) return;
        row.classList.add('event-new');
        setTimeout(() => row.classList.remove('event-new'), HIGHLIGHT_TIME);
    });
    seen = new Set(log.map((event) => event.uuid));
}

/** Shows the events that came in while the log was out of view as notifications, which stay until they are dismissed */
export function renderNotifications(): void {
    const log = getServiceState()?.log ?? [];
    const container = document.getElementById('event-notifications') as HTMLElement;

    // Whatever is in view needn't be notified about
    if (eventsVisible()) log.forEach((event) => dismissed.add(event.uuid));
    sessionStorage.setItem(DISMISSED_KEY, JSON.stringify([...dismissed]));

    const pending = log.filter((event) => !event.cleared && !dismissed.has(event.uuid));
    container.replaceChildren(...pending.slice(0, MAX_NOTIFICATIONS).map(createNotification));

    if (pending.length <= MAX_NOTIFICATIONS) return;
    const more = document.createElement('div');
    more.className = 'event-notification-more';
    more.textContent = `${pending.length - MAX_NOTIFICATIONS} more`;
    container.appendChild(more);
}

function createNotification(event: LogEvent): HTMLElement {
    const notification = cloneTemplate('event-notification-template');
    notification.dataset.event = event.uuid;
    notification.querySelector('[data-field="label"]')!.textContent = `${event.time} ${event.label}`;
    notification.querySelector('[data-action="open"]')!.addEventListener('click', () => {
        dismiss(event.uuid);
        showEvents();
        openEvent(event);
    });
    notification.querySelector('[data-action="dismiss"]')!.addEventListener('click', () => dismiss(event.uuid));
    return notification;
}

function dismiss(uuid: string): void {
    dismissed.add(uuid);
    renderNotifications();
}
