/** The elements the compendium editor builds its forms from */

/** Creates an element with a class and text */
export function create<K extends keyof HTMLElementTagNameMap>(tag: K, className = '', text = ''): HTMLElementTagNameMap[K] {
    const element = document.createElement(tag);
    element.className = className;
    element.textContent = text;
    return element;
}

/** Writes out a code such as GREATER_RESISTANCE as "Greater resistance" */
export function formatCode(code: string): string {
    const words = code.replace(/_/g, ' ').toLowerCase();
    return words.charAt(0).toUpperCase() + words.slice(1);
}

/** An option of a select, as its value and the text it shows */
export type SelectOption = [value: string | number, label: string];

/** Creates a select of the given options, with the given value chosen */
export function createSelect(options: SelectOption[], value: string | number | null, className = ''): HTMLSelectElement {
    const select = create('select', className);
    for (const [key, label] of options) {
        const option = create('option', '', label);
        option.value = String(key);
        select.appendChild(option);
    }
    select.value = String(value ?? '');
    return select;
}

/** Creates a required text input, which passes what is typed on */
export function createTextInput(value: string, placeholder: string, onInput: (value: string) => void, maxLength = 255): HTMLInputElement {
    const input = create('input', 'underlined');
    input.type = 'text';
    input.maxLength = maxLength;
    input.required = true;
    input.placeholder = placeholder;
    input.value = value;
    input.addEventListener('input', () => onInput(input.value));
    return input;
}

/** Creates a number input, which passes what is typed on, or null when it is emptied */
export function createNumberInput(value: number | null, onInput: (value: number | null) => void, min: number, max?: number): HTMLInputElement {
    const input = create('input', 'underlined');
    input.type = 'number';
    input.min = String(min);
    if (max !== undefined) input.max = String(max);
    input.value = value === null ? '' : String(value);
    input.addEventListener('input', () => onInput(input.value === '' ? null : Number(input.value)));
    return input;
}

/** Creates the × button that removes a row */
export function createRemoveButton(remove: () => void, title = 'Remove'): HTMLButtonElement {
    const button = create('button', 'template-remove', '×');
    button.type = 'button';
    button.title = title;
    button.addEventListener('click', remove);
    return button;
}
