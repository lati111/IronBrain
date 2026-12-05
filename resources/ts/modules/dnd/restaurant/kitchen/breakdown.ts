import {formatBonus} from "./elements";
import {QualityStages, ServiceStages} from "./types";

/** What each stage added to the quality of a meal or the service of a table, shown when hovering over them */

/** The name each stage of a meal's quality is listed under, in the order they happen */
const QUALITY_STAGES: Record<string, string> = {
    prep: 'Prep',
    prep_equipment: 'Prep equipment',
    prep_multiplier: 'Prep equipment multiplier',
    cooking_equipment: 'Cooking equipment',
    cooking_multiplier: 'Cooking equipment multiplier',
    cooking: 'Cooking',
    roll: 'Roll',
    absence: 'Unattended',
    conversion: 'Cooker modifier',
    burnt: 'Burnt',
    boosts: 'Boosts',
    reheated: 'Reheated',
    ingredients: 'Ingredients',
    difficulty: 'Difficulty',
    serving_multiplier: 'Serving equipment multiplier',
    serving_equipment: 'Serving equipment',
    temperature: 'Lost temperature',
    fresh: 'Fresh',
};

/** The name each stage of a table's service is listed under, in the order they happen */
const SERVICE_STAGES: Record<string, string> = {
    entrance: 'Waiting at the entrance',
    ordering: 'Waiting to order',
    substitutions: 'Swapped recipes',
    removals: 'Refused orders',
    waiter: 'Waiter',
    serving: 'Service speed',
    bill: 'Waiting for the bill',
    crowding: 'Sharing the table',
    workload: 'Waiter workload',
};

/** Shows a stage's share rounded to two decimals, with its sign */
export function formatShare(share: number): string {
    return formatBonus(Math.round(share * 100) / 100);
}

/** Lists what each stage added to a meal's quality, such as "Prep +2", leaving out the stages that added nothing */
export function describeQualityStages(stages: QualityStages): string[] {
    return describeStages(stages, QUALITY_STAGES);
}

/** Lists what each stage added to a table's service quality, leaving out the stages that added nothing */
export function describeServiceStages(stages: ServiceStages): string[] {
    return describeStages(stages, SERVICE_STAGES);
}

function describeStages(stages: Record<string, number>, labels: Record<string, string>): string[] {
    return Object.entries(labels)
        .filter(([key]) => (stages[key] ?? 0) !== 0)
        .map(([key, label]) => `${label} ${formatShare(stages[key])}`);
}
