import {getData} from "../../../../main";
import {setGuestlist, state} from "./state";

/** The day of the calendar whose guestlist is shown, and the controls to move between days */

/** Shows the date of the guestlist in the date input */
export function renderDate(): void {
    (document.getElementById('guestlist-date') as HTMLInputElement).value = state.date;
}

/**
 * Shows the guestlist of a day
 * @param date The day as Y-m-d, which is ignored when empty
 */
export async function showDate(date: string): Promise<void> {
    if (date === '') return;

    const formData = new FormData();
    formData.append('date', date);
    const response = await getData(state.apiUrl, formData);
    setGuestlist(response.data);
}

/**
 * Shows the guestlist of a day relative to the one shown
 * @param days How many days to move, negative to go back
 */
export async function shiftDate(days: number): Promise<void> {
    const date = new Date(`${state.date}T00:00:00Z`);
    date.setUTCDate(date.getUTCDate() + days);
    await showDate(date.toISOString().substring(0, 10));
}

/** Shows the guestlist of the restaurant's current day */
export async function showToday(): Promise<void> {
    await showDate(state.today);
}
