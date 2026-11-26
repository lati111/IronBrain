/**
 * The variable cheatsheet: a searchable list of the variables formulas and descriptions can use, shown over whatever
 * is open. It closes with Escape or a click outside it, and returns focus to where it was opened from
 */

import {state} from "./state";
import {create} from "./dom";

let overlay: HTMLElement | null = null;
/** The element that had focus when the cheatsheet was opened */
let opener: HTMLElement | null = null;

export function openCheatsheet(): void {
    if (overlay !== null) return;

    opener = document.activeElement instanceof HTMLElement ? document.activeElement : null;

    const search = create('input', 'underlined flex-1 min-w-0');
    search.type = 'search';
    search.placeholder = 'Search variables...';
    search.autocomplete = 'off';

    const close = create('button', 'cancel_interactive px-3 py-1', 'Close');
    close.type = 'button';
    close.addEventListener('click', closeCheatsheet);

    const top = create('div', 'flex items-center gap-2 p-3 border-b');
    top.append(create('h3', 'text-xl font-semibold whitespace-nowrap', 'Variables'), search, close);

    const body = create('div', 'cheatsheet-body');
    const render = () => renderVariables(body, search.value.trim().toLowerCase());
    search.addEventListener('input', render);
    render();

    const dialog = create('div', 'cheatsheet-dialog');
    dialog.setAttribute('role', 'dialog');
    dialog.setAttribute('aria-modal', 'true');
    dialog.append(top, body);

    overlay = create('div', 'cheatsheet-overlay');
    overlay.appendChild(dialog);
    overlay.addEventListener('mousedown', (event) => {
        if (event.target === overlay) closeCheatsheet();
    });
    document.body.appendChild(overlay);

    // Captured on the window so Escape closes only the cheatsheet, and not the modal it was opened from
    window.addEventListener('keydown', onKeydown, true);
    search.focus();
}

export function closeCheatsheet(): void {
    if (overlay === null) return;

    overlay.remove();
    overlay = null;
    window.removeEventListener('keydown', onKeydown, true);

    if (opener !== null && opener.isConnected) opener.focus();
    opener = null;
}

function onKeydown(event: KeyboardEvent): void {
    if (event.key === 'Escape') {
        event.preventDefault();
        event.stopPropagation();
        closeCheatsheet();
    } else if (event.key === 'Tab' && overlay !== null) {
        // Keeps focus inside the cheatsheet while it is open
        const focusable = Array.from(overlay.querySelectorAll<HTMLElement>('input, button'));
        const first = focusable[0];
        const last = focusable[focusable.length - 1];
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    }
}

function renderVariables(body: HTMLElement, search: string): void {
    const children: HTMLElement[] = [];

    if (search === '') {
        const help = create('div', 'cheatsheet-help');
        help.append(
            create('p', '', 'Variables take the value of the creature that has the trait. Write them between angle brackets in formulas and in the descriptions of traits and their actions.'),
            create('p', '', 'Formulas are worked out as a sum of numbers, variables, + - * / and brackets, so <CON>+<PROF> and CON+PROF are the same, and a formula can start with a sign, such as +<10>.'),
            create('p', '', 'Descriptions show the value next to what was written: "It has <CON+PROF> charges" becomes "It has 4 (CON+PROF) charges". Anything that is not a variable is left as typed.'),
            create('p', '', 'A trait can add variables of its own under Variables, which only it can use. A set variable, such as the damage dice of a bite, is given a value by each creature the trait is added to. A prompt variable is asked for when the trait is used.'),
            create('p', '', 'While typing a variable, press Enter or Tab to complete the suggestion.'),
        );
        children.push(help);
    }

    const groups = new Map<string, HTMLElement[]>();
    for (const variable of state.variables) {
        const text = `${variable.names.join(' ')} ${variable.description} ${variable.group}`.toLowerCase();
        if (!text.includes(search)) continue;

        const names = create('div', 'cheatsheet-names');
        names.appendChild(create('code', 'font-semibold', variable.names[0]));
        if (variable.names.length > 1) {
            names.appendChild(create('span', 'text-sm text-gray-500', `also ${variable.names.slice(1).join(', ')}`));
        }

        const row = create('div', 'cheatsheet-row');
        row.append(names, create('span', '', variable.description));
        groups.set(variable.group, [...(groups.get(variable.group) ?? []), row]);
    }

    for (const [group, rows] of groups) {
        children.push(create('h4', 'template-heading', group), ...rows);
    }

    if (groups.size === 0) children.push(create('p', 'template-none', 'No variables match'));

    body.replaceChildren(...children);
}
