/** Suggests the recipe tags while typing in a field with comma separated tags */

interface TagSuggestion {
    tag: string;
    /** How many recipes have the tag */
    count: number;
}

/**
 * Ranks how closely a tag matches what was typed, where lower is closer: a prefix, then somewhere within the tag, then
 * with the typed letters in order but spread out. Everything matches when nothing was typed yet
 * @param tag The tag
 * @param query What was typed, in lowercase
 * @return The rank, or null when the tag doesn't match
 */
function rankTagMatch(tag: string, query: string): number | null {
    if (query === '') return 0;

    const lower = tag.toLowerCase();
    if (lower.startsWith(query)) return 0;
    if (lower.includes(query)) return 1;

    let position = 0;
    for (const letter of lower) {
        if (letter === query[position]) position++;
    }
    return position === query.length ? 2 : null;
}

/**
 * Gets the tags to suggest for what is being typed, closest match first and then those on the most recipes
 * @param counts How many recipes have each tag
 * @param query What was typed, in lowercase
 * @param entered The tags already in the field, in lowercase, which aren't suggested again
 */
function getTagSuggestions(counts: Record<string, number>, query: string, entered: Set<string>): TagSuggestion[] {
    return Object.entries(counts)
        .flatMap(([tag, count]) => {
            // A tag that has been typed out in full has nothing left to complete
            const rank = entered.has(tag) || tag === query ? null : rankTagMatch(tag, query);
            return rank === null ? [] : [{suggestion: {tag, count}, rank}];
        })
        .sort((a, b) => a.rank - b.rank || b.suggestion.count - a.suggestion.count || a.suggestion.tag.localeCompare(b.suggestion.tag))
        .map(({suggestion}) => suggestion)
        .slice(0, 8);
}

/**
 * Suggests the tags of the recipes while typing in a field with comma separated tags. Tab picks the top suggestion,
 * and the arrow keys and enter pick another one
 * @param input The field to add suggestions to
 * @param getCounts Gets how many recipes have each tag, at the moment suggestions are made
 */
export function attachTagAutocomplete(input: HTMLInputElement, getCounts: () => Record<string, number>): void {
    const list = document.createElement('div');
    list.className = 'restaurant-autocomplete hidden';
    list.setAttribute('role', 'listbox');
    input.parentElement!.classList.add('relative');
    input.parentElement!.appendChild(list);
    input.autocomplete = 'off';

    let suggestions: TagSuggestion[] = [];
    let active = -1;

    /** Finds the tag being typed, which runs from the comma before the caret to the next comma */
    const getSegment = () => {
        const caret = input.selectionStart ?? input.value.length;
        const start = input.value.lastIndexOf(',', caret - 1) + 1;
        const comma = input.value.indexOf(',', caret);
        return {start, caret, end: comma === -1 ? input.value.length : comma};
    };

    const hide = () => {
        list.classList.add('hidden');
        suggestions = [];
        active = -1;
    };

    const highlight = () => {
        [...list.children].forEach((child, index) => child.classList.toggle('restaurant-autocomplete-active', index === active));
        list.children[active]?.scrollIntoView({block: 'nearest'});
    };

    const accept = (suggestion: TagSuggestion) => {
        const {start, end} = getSegment();
        const atEnd = end === input.value.length;
        const insert = (start > 0 ? ' ' : '') + suggestion.tag + (atEnd ? ', ' : '');

        input.value = input.value.slice(0, start) + insert + input.value.slice(end);
        const caret = start + insert.length;
        input.setSelectionRange(caret, caret);
        hide();
    };

    const refresh = () => {
        const {start, caret, end} = getSegment();
        const query = input.value.slice(start, caret).trim().toLowerCase();
        const others = (input.value.slice(0, start) + ',' + input.value.slice(end)).split(',').map(tag => tag.trim().toLowerCase());

        suggestions = getTagSuggestions(getCounts(), query, new Set(others));
        active = -1;
        list.replaceChildren();
        if (suggestions.length === 0) {
            list.classList.add('hidden');
            return;
        }

        for (const suggestion of suggestions) {
            const option = document.createElement('button');
            option.type = 'button';
            option.className = 'restaurant-autocomplete-option';
            option.setAttribute('role', 'option');
            option.tabIndex = -1;
            option.append(suggestion.tag);

            const count = document.createElement('span');
            count.className = 'restaurant-autocomplete-count';
            count.textContent = String(suggestion.count);
            option.appendChild(count);

            // Pressing down rather than clicking, as that happens before the field loses focus and hides the list
            option.addEventListener('mousedown', event => {
                event.preventDefault();
                accept(suggestion);
            });
            list.appendChild(option);
        }
        list.classList.remove('hidden');
    };

    input.addEventListener('input', refresh);
    input.addEventListener('focus', refresh);
    input.addEventListener('click', refresh);
    input.addEventListener('blur', hide);
    input.addEventListener('keydown', event => {
        if (suggestions.length === 0) return;

        switch (event.key) {
            case 'ArrowDown':
            case 'ArrowUp': {
                event.preventDefault();
                const step = event.key === 'ArrowDown' ? 1 : -1;
                active = active === -1 ? (step === 1 ? 0 : suggestions.length - 1) : (active + step + suggestions.length) % suggestions.length;
                highlight();
                break;
            }
            case 'Enter':
                // Only when one was picked, so enter still submits the form otherwise
                if (active !== -1) {
                    event.preventDefault();
                    accept(suggestions[active]);
                }
                break;
            case 'Tab':
                if (!event.shiftKey) {
                    event.preventDefault();
                    accept(suggestions[Math.max(active, 0)]);
                }
                break;
            case 'Escape':
                event.stopPropagation();
                hide();
                break;
        }
    });
}
