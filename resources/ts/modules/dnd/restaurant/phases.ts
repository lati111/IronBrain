/** The phases of a service day that guests and groups on the guestlist are expected in, in the order they happen */

/** The phases, as the server names them and as they are shown */
export const PHASES: {value: string, label: string}[] = [
    {value: 'opening', label: 'Opening'},
    {value: 'morning', label: 'Morning'},
    {value: 'lunch_rush', label: 'Lunch rush'},
    {value: 'afternoon', label: 'Afternoon'},
];

/**
 * Gets the name a phase is shown with
 * @param phase The phase, as the server names it
 * @return The label of the phase
 */
export function describePhase(phase: string): string {
    return PHASES.find((entry) => entry.value === phase)!.label;
}
