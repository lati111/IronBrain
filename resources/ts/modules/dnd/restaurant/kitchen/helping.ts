import {createProgressBar, createSpan, formatMinutes} from "./elements";
import {getServiceState} from "./state";
import {Employee, TableCleaningJob} from "./types";

/** Who helps out in the serving area, and how far along their help is */

/** Joins names as a sentence, such as "Enna, Olivia and Sam" */
function joinNames(names: string[]): string {
    return names.length > 1 ? `${names.slice(0, -1).join(', ')} and ${names[names.length - 1]}` : names[0];
}

/** Describes who clean a table, such as "Enna cleans" or "Enna and Olivia clean" */
export function describeCleaners(job: TableCleaningJob): string {
    const employees = getServiceState()!.employees;
    const names = [job.employee_uuid, ...job.helper_uuids]
        .map((uuid) => employees.find((employee) => employee.uuid === uuid)?.name)
        .filter((name): name is string => name !== undefined);

    return names.length === 0 ? 'Cleaning' : `${joinNames(names)} ${names.length > 1 ? 'clean' : 'cleans'}`;
}

/** Finds how far along the job of a helper is and how long until it is done, whether it is a trip or cleaning tables */
function findHelp(helper: Employee): {progress: number, minutes_left: number | null} | null {
    const state = getServiceState()!;
    const trip = state.waiting.find((job) => job.employee_uuid === helper.uuid);
    if (trip !== undefined) return trip;

    return state.table_cleaning.find((job) => job.helper_uuids.includes(helper.uuid)) ?? null;
}

/** Draws a row for every employee in the serving area with what they are helping with and how long it takes */
export function renderHelping(container: HTMLElement): void {
    const helpers = getServiceState()!.employees.filter((employee) => employee.stations.includes('serving'));
    container.classList.toggle('hidden', helpers.length === 0);

    container.replaceChildren(...helpers.map((helper) => {
        const row = document.createElement('div');
        row.className = 'kitchen-help-row';

        const help = findHelp(helper);
        const time = help?.minutes_left != null ? ` · ${formatMinutes(help.minutes_left)}` : '';
        row.append(createSpan(helper.name, 'kitchen-help-name'), createSpan(`${helper.task}${time}`, 'kitchen-help-task'));
        if (help !== null) row.appendChild(createProgressBar(help.progress));

        return row;
    }));
}
