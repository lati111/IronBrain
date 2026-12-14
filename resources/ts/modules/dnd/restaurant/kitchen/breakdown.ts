import {formatBonus} from "./elements";
import {TooltipLine} from "./tooltip";
import {QualityEquipment, QualitySources, QualityStages, ServiceStages} from "./types";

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
    plating: 'Plating skill',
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
    clean: 'Clean table',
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

/** Lists what each stage added to a meal's quality like describeQualityStages, with who or what it came from */
export function describeMealStages(stages: QualityStages, sources: QualitySources): TooltipLine[] {
    return Object.entries(QUALITY_STAGES)
        .filter(([key]) => (stages[key] ?? 0) !== 0)
        .map(([key, label]) => ({text: `${label} ${formatShare(stages[key])}`, detail: describeSource(key, sources)}));
}

/** Explains where a stage of a meal's quality came from, or null for the stages that need no explaining */
function describeSource(stage: string, sources: QualitySources): string | null {
    switch (stage) {
        case 'prep':
            return sources.prepper ? `${sources.prepper}, the best at prep` : null;
        case 'prep_equipment':
        case 'cooking_equipment':
            return listEquipment(sources[stage] ?? [], (piece) => piece.bonus !== 0 ? formatBonus(piece.bonus) : null);
        case 'prep_multiplier':
            return listEquipment(sources.prep_equipment ?? [], formatMultiplier);
        case 'cooking_multiplier':
            return listEquipment(sources.cooking_equipment ?? [], formatMultiplier);
        case 'cooking':
            return Object.entries(sources.cooks).map(([name, share]) => `${name} ${share}% of the cooking`).join(', ') || null;
        case 'absence':
            return sources.absent > 0 ? `Nobody was cooking for ${sources.absent}% of the time` : null;
        default:
            return null;
    }
}

/** Lists the equipment that added something, such as "Oven +2, Pan +1" */
function listEquipment(equipment: QualityEquipment[], describe: (piece: QualityEquipment) => string | null): string | null {
    const pieces = equipment.flatMap((piece) => {
        const added = describe(piece);
        return added !== null ? [`${piece.name} ${added}`] : [];
    });

    return pieces.join(', ') || null;
}

/** Shows what share of the quality a piece of equipment adds, such as "+30%" */
function formatMultiplier(piece: QualityEquipment): string | null {
    return piece.multiplier !== 0 ? `${formatBonus(Math.round(piece.multiplier * 100))}% of the quality` : null;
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
