import {BoostTarget} from "../shared";
/** The service state as the server sends it, shared by the kitchen and the floor */

export type MealStatus = 'planned' | 'prepped' | 'cooking' | 'done' | 'serving';

interface Clock {
    date: string;
    time: string;
    opening_time: string;
    closing_time: string;
    /** What the orders placed during the current service are worth */
    shift_total: number;
    /** How well the restaurant is thought of, from 1 to 5 */
    reputation: number;
}

/** An ingredient, with how much is in the storage spaces and how much in the pile brought in during service */
export interface ServiceIngredient {
    uuid: string;
    name: string;
    icon: string | null;
    stored: number;
    pile: number;
}

export interface KitchenRecipe {
    uuid: string;
    /** The base recipe this is a variant of, which it is listed under */
    parent_uuid: string | null;
    name: string;
    /** What kind of recipe it is, such as a meal or drink */
    type: string;
    category: string | null;
    tags: string[];
    /** What the recipe is ordered at: its sale price while on sale */
    price: number;
    /** The usual price of the recipe */
    base_price: number;
    on_sale: boolean;
    /** Whether the recipe is on the menu, which guests who order from the menu are limited to */
    on_menu: boolean;
    prep_time: number;
    cooking_time: number;
    /** Ingredients taken by category, of which the one to use is chosen when planning the meal */
    categories: KitchenRecipeCategory[];
    /** Ingredients taken outright, of which a variant can be used instead */
    ingredients: KitchenRecipeIngredient[];
    /** The type of cooker it needs, or null for any */
    cooker_type: string | null;
    /** The equipment it takes, of which a variant can be used instead */
    equipment: KitchenRecipeEquipment[];
}

export interface KitchenRecipeEquipment {
    equipment_uuid: string;
    stage: 'prep' | 'cooking' | 'serving';
    amount: number;
    /** The equipment itself first, then its variants, with how many of each are clean */
    options: {uuid: string, name: string, clean: number}[];
}

interface KitchenRecipeCategory {
    category: string;
    amount: number;
    /** The ingredients of the category, with how much of each is in storage and the pile together */
    options: KitchenIngredientOption[];
}

interface KitchenRecipeIngredient {
    ingredient_uuid: string;
    amount: number;
    /** The ingredient itself first, then its variants */
    options: KitchenIngredientOption[];
}

export interface KitchenIngredientOption {
    uuid: string;
    name: string;
    /** How much is in storage and the pile together */
    available: number;
    quality: number;
}

interface Cooker {
    uuid: string;
    name: string;
    /** The internal code of what type of cooker it is, such as stove */
    type: string;
    type_label: string;
    /** How many pieces of the cooker there are, each holding one meal */
    slots: number;
}

/** A piece of equipment that makes a cooker of one type act as another type, when a meal is cooked in it */
export interface KitchenModifier {
    uuid: string;
    name: string;
    /** The type of cooker it goes on, and the type it makes that cooker act as */
    from: string;
    to: string;
    to_label: string;
    /** How many pieces are clean */
    clean: number;
}

export interface KitchenEquipment {
    uuid: string;
    name: string;
    category_label: string;
    /** In minutes, for each piece */
    cleaning_time: number;
    /** How many pieces are owned or stored in total */
    amount: number;
    in_use: number;
    dirty: number;
    clean: number;
}

export interface Meal {
    uuid: string;
    recipe_uuid: string;
    name: string;
    /** The category of the meal's recipe, by which other recipes can require it */
    recipe_category: string | null;
    status: MealStatus;
    /** Whether a cook is still moving it to or from its cooker */
    moving: boolean;
    /** The minutes until it is moved, or null when it is not moving */
    moving_minutes_left: number | null;
    prep_time: number;
    cooker_uuid: string | null;
    cooker_slot: number | null;
    cooking_minutes_left: number | null;
    /** How far along cooking is, from 0 to 1, or null when not cooking */
    cooking_progress: number | null;
    expires_in_minutes: number | null;
    spoiled: boolean;
    /** How much of its fresh time is left, from 0 to 1 */
    freshness: number;
    /** Minutes of its fresh time left, or null when it is no longer fresh */
    fresh_minutes_left: number | null;
    /** Whether it has been servable for as long as its recipe says, which costs satisfaction */
    old: boolean;
    /** Minutes until it becomes old, or null when it is old already or never gets old */
    old_in_minutes: number | null;
    /** Whether the dish is served hot or cold, or null for any temperature */
    temperature: 'hot' | 'cold' | null;
    /** How much of its temperature is left, from 0 to 1, or null when it is neither hot nor cold */
    heat: number | null;
    /** Minutes until it is lukewarm, or null when it is neither hot nor cold or already lukewarm */
    heat_minutes_left: number | null;
    /** Whether it lost its temperature altogether, which costs satisfaction */
    lukewarm: boolean;
    /** Whether it is waiting to be served and can be put back on a cooker to get hot or cold again */
    reheatable: boolean;
    /** Whether it is on a cooker to get hot or cold again, rather than to cook */
    reheating: boolean;
    portions_left: number;
    /** The quality the meal is served at, once the cook rolled for it */
    quality: number | null;
    /** How well it turned out, as rolled by the cook, before anything is added */
    quality_roll: number | null;
    quality_stages: QualityStages;
    quality_sources: QualitySources;
    /** The difficulty its true quality has to meet: the recipe's, with what its ingredients add */
    difficulty: number;
    /** Whether its true quality fell short of its difficulty, so it can't be served */
    substandard: boolean;
    /** How fast it is being worked on while prepped or cooking, where 1 is normal */
    speed: number | null;
    /** Whether the meal is done cooking or ready to serve */
    finished: boolean;
    /** Other meals still to be put in before it can be cooked */
    missing_meals: MissingMeal[];
}

/**
 * What each stage added to a meal's quality, in the order they happen. Prep, the equipment multipliers, cooking, the
 * roll, the absence and burning make up the true quality, which has to meet the difficulty, while the rest is bonus
 * quality
 */
export type QualityStages = Record<string, number>;

/** A piece of equipment that added to a meal's quality, by a flat bonus and by a share of the quality it had */
export interface QualityEquipment {
    name: string;
    bonus: number;
    multiplier: number;
}

/** Who and what the quality of a meal came from, which explains what each stage added */
export interface QualitySources {
    /** The employee at prep with the best prep quality, once prepped */
    prepper?: string | null;
    prep_equipment?: QualityEquipment[];
    cooking_equipment?: QualityEquipment[];
    /** The percentage of the cooking time each cook was there, by name */
    cooks: Record<string, number>;
    /** The percentage of the cooking time nobody was there */
    absent: number;
}

/** What each step of an order added to its service quality */
export type ServiceStages = Record<string, number>;

/** Another meal a meal still waits on: of a specific recipe, or of any recipe of a category */
export interface MissingMeal {
    recipe_uuid: string | null;
    category: string | null;
    name: string;
    portions: number;
}

/** What is happening to a plated portion, until it is served */
export type PlateStatus = 'plating' | 'ready' | 'planned' | 'serving';

/** A plated portion, from being plated until it is brought to its table */
export interface Plate {
    uuid: string;
    recipe_uuid: string;
    name: string;
    status: PlateStatus;
    /** How long the portion stays servable in total, which the minutes until it is old are a part of */
    servable_minutes: number;
    /** The minutes until it is plated, or null while no plater is on it */
    plating_minutes_left: number | null;
    /** The quality of the meal it was plated from, with the serving equipment added */
    quality: number | null;
    quality_stages: QualityStages | null;
    /** Minutes until the portion spoils, as the meal would in the serving area */
    expires_in_minutes: number | null;
    spoiled: boolean;
    /** How much of its fresh time is left, from 0 to 1 */
    freshness: number;
    /** Minutes of its fresh time left, or null when it is no longer fresh */
    fresh_minutes_left: number | null;
    /** Whether it has been servable for as long as its recipe says, which costs satisfaction */
    old: boolean;
    /** Minutes until it becomes old, or null when it is old already or never gets old */
    old_in_minutes: number | null;
    /** Whether the dish is served hot or cold, or null for any temperature */
    temperature: 'hot' | 'cold' | null;
    /** How much of its temperature is left, from 0 to 1, or null when it is neither hot nor cold */
    heat: number | null;
    /** Minutes until it is lukewarm, or null when it is neither hot nor cold or already lukewarm */
    heat_minutes_left: number | null;
    /** Whether it lost its temperature altogether, which costs satisfaction */
    lukewarm: boolean;
}

export interface OrderItem {
    uuid: string;
    /** The round of the order it was ordered in */
    round: number;
    recipe_uuid: string | null;
    name: string;
    customer_uuid: string | null;
    customer_name: string | null;
    price: number;
    served: boolean;
    /** Whether a plate was set aside for it, which the waiter is bringing */
    on_the_way: boolean;
    consumed: boolean;
    /** How much of the portion has been eaten, from 0 to 1 */
    eaten: number;
    /** The quality it was served at, and what each stage added to it */
    quality: number | null;
    quality_stages: QualityStages | null;
    /** How the customer liked the meal itself, before the service is added, once served */
    meal_satisfaction: number | null;
    /** How satisfied the customer is, from 1 up, with the service as it stands until the order is finished */
    satisfaction: number | null;
    /** Whether the customer was dismissed by the players, which lowered the rating */
    dismissed: boolean;
}

/** A part of a customer's auto-order that is left to the one taking the order */
export interface PendingOption {
    customer_uuid: string;
    customer_name: string;
    /** The place of the part in the customer's auto-order */
    index: number;
    /** The recipe asked for, or null for a recommendation */
    recipe_uuid: string | null;
    recommendation: boolean;
    type: string | null;
    categories: string[];
    forbidden_categories: string[];
    tags: string[];
    forbidden_tags: string[];
    ingredients: string[];
    forbidden_ingredients: string[];
    /** The recipes that can be picked for it */
    choices: {uuid: string, name: string, price: number, penalty: boolean, over_budget: boolean}[];
    /** The recipes that can be suggested instead when nothing can be picked for it and it accepts substitutes */
    substitutes: {uuid: string, name: string, price: number, penalty: number, over_budget: boolean}[];
    /** Why nothing can be picked for it, when there are no choices */
    reason: string | null;
}

/** How a round of an order is coming along */
export interface OrderRound {
    round: number;
    status: 'taking' | 'taken' | 'open' | 'fulfilled';
    ordered_minutes_ago: number;
    fulfilled_minutes_ago: number | null;
    wait_offset: number;
    /** Whether every portion of the round has been eaten */
    eaten: boolean;
}

/** An order that is still being served or eaten */
export interface Order {
    uuid: string;
    table_uuid: string | null;
    /** The group at the table that the order belongs to */
    group: number;
    /** Taking while the waiter takes it, taken until what was ordered is noted down, then open until everything is
     * served */
    status: 'taking' | 'taken' | 'open' | 'fulfilled';
    /** The round the order is on, as a table that orders again adds a round to its order */
    round: number;
    /** How each round is coming along, from the first */
    rounds: OrderRound[];
    /** What the items are worth together */
    total_price: number;
    tip: number;
    discount: number;
    /** What the table pays once the order is finished: the items, less the discount, plus the tip */
    payable: number;
    /** How many minutes the table may wait for its food before the service suffers */
    wait_offset: number;
    ordered_at: string;
    ordered_minutes_ago: number;
    fulfilled_minutes_ago: number | null;
    /** Whether the table asked for the bill, after which the wait until it is settled counts against the service */
    bill_requested: boolean;
    /** Whether the waiter arrived with the bill, which is then settled to finish the order */
    bill_taken: boolean;
    /** Whether every portion has been eaten */
    eaten: boolean;
    /** What the table's auto-orders still leave to the one taking the order, while the order is taken */
    pending: PendingOption[];
    items: OrderItem[];
    /** How satisfied the table is with what has been served so far, or null before anything was */
    satisfaction: number | null;
    /** How well the meals served so far were liked on their own, or null before anything was */
    meal_satisfaction: number | null;
    /** What the service adds to the satisfaction of each portion */
    service_satisfaction: number;
    service_quality: number;
    service_stages: ServiceStages;
}

/** The bill of an order that was just finished, with how satisfied the table was and why */
export interface Bill {
    table_name: string | null;
    service_stages: ServiceStages;
    service_quality: number;
    /** What the service added to the satisfaction of each portion */
    service_satisfaction: number;
    satisfaction: number | null;
    items: BillItem[];
    /** What was paid for the food, less the discount */
    food: number;
    /** The tip in total, and the part of it the customers gave as they paid */
    tip: number;
    customer_tip: number;
    payable: number;
}

export interface BillItem {
    name: string;
    customer_name: string | null;
    price: number;
    quality: number | null;
    quality_stages: QualityStages | null;
    meal_satisfaction: number | null;
    satisfaction: number | null;
    dismissed: boolean;
}

/** The work areas employees can work in */
export type WorkStationCode = 'prep' | 'cleaning';

/** The areas of the kitchen employees work in: those with a queue of work, the cooking area looking after the
 * cookers, which only cook while someone works there, the cleaning of tables, which is all those there do, and
 * serving, where they help the waiters and cleaners */
export type StaffArea = WorkStationCode | 'cooking' | 'table_cleaning' | 'serving';

export interface Employee {
    uuid: string;
    name: string;
    icon: string | null;
    /** The area of the kitchen the employee works in, or null while idle or waiting tables */
    station: StaffArea | null;
    /** Every area they work in, which can be prep and cooking together, with prepping at half speed */
    stations: StaffArea[];
    /** The uuids of the tables the employee waits, when waiting tables rather than working in a work area */
    tables: string[];
    /** The task the employee is on, such as "Prepping Stew" */
    task: string;
    /** The player controlling the employee, if any */
    player_uuid: string | null;
    player_name: string | null;
}

/** Who is looking at the service. Players only control the employees assigned to them */
interface Viewer {
    user_uuid: string | null;
    player: boolean;
}

/** A job queued in a work area: prepping a meal, or cleaning pieces of equipment */
export interface WorkJob {
    uuid: string;
    meal_uuid: string | null;
    equipment_uuid: string | null;
    /** A conversion of an ingredient done in the prep area */
    conversion: ConversionJob | null;
    amount: number;
    /** How many minutes the job takes at normal speed */
    work: number;
    /** How far along the job is, from 0 to 1 */
    progress: number;
    /** Minutes until the job is done, counting the jobs before it, or null while nobody works in the area */
    minutes_left: number | null;
}

interface ConversionJob {
    input_name: string;
    input_amount: number;
    output_name: string;
    output_amount: number;
}

/** A boost that can be activated during service, as often as wanted */
export interface ServiceBoost {
    uuid: string;
    name: string;
    /** What it can be dropped on */
    targets: BoostTarget[];
    speed_bonus: number;
    minutes_off: number;
    quality_bonus: number;
    /** Minutes added to how long a meal it is dropped on stays fresh once served */
    fresh_for_bonus: number;
    duration: number;
}

/** A boost active now, with what it is on and how long it has left */
interface ActiveBoost {
    uuid: string;
    name: string;
    speed_bonus: number;
    equipment_uuid: string | null;
    cooker_uuid: string | null;
    /** The single piece of the cooker it is on, or null when on all of it */
    cooker_slot: number | null;
    meal_uuid: string | null;
    area: string | null;
    target_name: string;
    minutes_left: number;
}

/** A conversion of an ingredient into another, done in the prep area during service */
export interface ServiceConversion {
    uuid: string;
    input_name: string;
    output_name: string;
    /** How much of the output each piece of the input becomes */
    output_amount: number;
    /** How many minutes converting a piece takes at normal speed */
    minutes: number;
    /** How much of the input is stored and in the pile */
    available: number;
}

interface WorkStationState {
    /** The combined speed of the employees working there */
    speed: number;
    /** How far along the whole queue is, from 0 to 1, or null while there is nothing to do */
    progress: number | null;
    jobs: WorkJob[];
}

/** A table queued to be cleaned by an employee, who works through their queue in order */
export interface TableCleaningJob {
    uuid: string;
    table_uuid: string;
    employee_uuid: string;
    /** The employees from the serving area who help to clean it */
    helper_uuids: string[];
    /** Such as "Cleaning Booth" */
    task: string;
    /** How far along the job is, from 0 to 1 */
    progress: number;
    /** Minutes until the table is clean, counting the tables the employee cleans before it */
    minutes_left: number | null;
}

export interface ServiceState {
    clock: Clock;
    ingredients: ServiceIngredient[];
    conversions: ServiceConversion[];
    boosts: ServiceBoost[];
    active_boosts: ActiveBoost[];
    recipes: KitchenRecipe[];
    cookers: Cooker[];
    modifiers: KitchenModifier[];
    equipment: KitchenEquipment[];
    meals: Meal[];
    plates: Plate[];
    /** Whether plating gives speed from the plating skill, instead of quality */
    swift_plating: boolean;
    /** How far along the moving and plating that is queued is from 0 to 1, or null while there is none */
    serving_progress: number | null;
    employees: Employee[];
    stations: Record<WorkStationCode, WorkStationState>;
    /** The jobs of the waiters: taking orders and bringing plates */
    waiting: WaitingJob[];
    /** The tables queued to be cleaned, in the order each employee cleans them */
    table_cleaning: TableCleaningJob[];
    orders: Order[];
    /** What happens next, closest first, besides cleaning */
    events: ServiceEvent[];
    /** What happened, newest first */
    log: LogEvent[];
    viewer: Viewer;
    /** The players controlling employees that have the page open */
    online: string[];
    /** How many changes the restaurant has seen, sent along when refreshing to learn whether anything changed */
    version: number;
    /** The bill of the order just finished, only sent in reply to finishing it */
    bill?: Bill;
}

/** Something that happened during the service, which opens what it was about */
export interface LogEvent {
    uuid: string;
    label: string;
    /** What it opens, or null when it opens nothing */
    subject_type: 'order' | 'bill' | 'meal' | 'customer' | null;
    subject_uuid: string | null;
    /** When it happened, as H:i */
    time: string;
    /** Whether the owner moved the clock on since, which takes it off the notifications */
    cleared: boolean;
}

/** Something that happens ahead, which the clock can be moved forward to */
export interface ServiceEvent {
    label: string;
    /** The time it happens at, as H:i */
    at: string;
    /** How many minutes until then */
    minutes: number;
}

/** A job of a table's waiter: taking an order there, or bringing a plated portion */
export interface WaitingJob {
    uuid: string;
    table_uuid: string;
    order_uuid: string | null;
    /** Whether the job takes the bill of the order, instead of taking the order itself */
    billing: boolean;
    served_meal_uuid: string | null;
    /** The employee who took over the trip from the waiter, if one did */
    employee_uuid: string | null;
    /** Such as "Taking an order at Booth" or "Bringing Stew to Booth" */
    task: string;
    /** How far along the job is, from 0 to 1 */
    progress: number;
    /** Minutes until the job is done, counting the waiter's jobs before it, or null while nobody waits the table */
    minutes_left: number | null;
}
