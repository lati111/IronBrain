import {postOnce} from "../shared";
import {renderDate} from "./date";
import {renderGroups, renderPresets} from "./groups";
import {renderSidebar} from "./sidebar";

/** The guestlist as the server sends it, and the state of the guestlist page */

/** The meals a guest has an auto-order for, each with options of its own */
export type OrderMeal = 'main' | 'lunch' | 'extended';

/** The budget and chance of a meal other than the main one */
export interface MealSettings {
    /** The chance in percent that the guest has the meal, rolled once they have finished eating and consider staying on */
    chance: number;
    /** The most they spend on the meal in total, tips included */
    budget: number | null;
}

/** One thing a guest orders: a set recipe, or the criteria to find a recipe by */
export interface OrderOption {
    /** The meal the option is ordered for */
    meal: OrderMeal;
    recipe_uuid: string | null;
    /** The chance in percent that the guest wants this, rolled when their order is placed */
    chance: number;
    /** Whether the order taker may suggest any recipe of the same category instead of a set recipe */
    accepts_substitutes: boolean;
    /** Whether the order taker may suggest a variant of a set recipe */
    accepts_variants: boolean;
    /** Whether the guest asks the order taker to choose a recipe that fits the criteria */
    recommendation: boolean;
    type: string | null;
    /** The categories the recipe is one of */
    categories: string[];
    /** The categories the recipe is none of */
    forbidden_categories: string[];
    /** The tags the recipe has all of */
    tags: string[];
    /** The tags the recipe has none of */
    forbidden_tags: string[];
    /** The names of the ingredients the recipe contains all of */
    ingredients: string[];
    /** The names of the ingredients the recipe contains none of */
    forbidden_ingredients: string[];
    /** The most the option costs, tip included */
    budget: number | null;
}

/** A customer of the restaurant, who can be put on the guestlist */
export interface Customer {
    uuid: string;
    name: string;
    description: string | null;
}

/** A guest of a day, or a saved random guest */
export interface Guest {
    uuid: string;
    /** The group the guest is in, or null when they are on the day without one */
    group_uuid?: string | null;
    /** The phase of the day the guest is expected in */
    phase?: string;
    /** The phases a random guest can be filled into a day in */
    phases?: string[];
    /** From 1 for the most common random guest to 10 for the rarest */
    rarity?: number;
    /** The customer the guest is, or null for a random guest */
    customer_uuid?: string | null;
    /** Whether the guest is made up anew from a preset each time their group arrives */
    random?: boolean;
    /** How many customers a random guest arrives as, together */
    quantity?: number;
    name: string;
    hidden_name: string | null;
    description: string | null;
    tip_expectation: number;
    tip_rate: number;
    tip_cap: number;
    /** The most they spend on the main meal in total, tips included */
    budget: number | null;
    /** How much they go for meals that are already cooking or cooked */
    kitchen_preference: 'ignores' | 'prefers' | 'always';
    /** How much they go for meals that are on sale */
    sales_preference: 'ignores' | 'mildly' | 'prefers' | 'greatly';
    /** Whether they only order what is on the menu */
    menu_preference: 'on_menu' | 'ignores';
    auto_order: OrderOption[];
    /** The settings of the lunch and extended meals */
    meals: Record<'lunch' | 'extended', MealSettings>;
    /** Whether the guest orders at the table, ignoring their own order */
    manual_order: boolean;
    /** The fewest minutes they stay for, from when they arrive */
    stay_min: number;
    /** The most minutes they stay for, from when they arrive */
    stay_max: number;
    /** The fewest minutes they extend their stay by */
    extension_min: number;
    /** The most minutes they extend their stay by */
    extension_max: number;
    /** The most minutes they stay, however often they extend their stay */
    max_stay: number;
}

export interface Group {
    uuid: string;
    /** The day the group is expected on, as Y-m-d */
    date: string;
    /** The phase of the day the group is expected in */
    phase: string;
    guests: Guest[];
}

/** A recipe an order can be set to */
export interface GuestRecipe {
    uuid: string;
    name: string;
    type: string;
    category: string | null;
    tags: string[];
    price: number;
}

/** A random guest that filling a day suggests, which arrives as as many customers as its quantity */
export interface SuggestedGuest {
    phase: string;
    preset_uuid: string;
    quantity: number;
}

export interface Guestlist {
    /** The day the groups are expected on, as Y-m-d */
    date: string;
    groups: Group[];
    /** The guests of the day that are in no group */
    unassigned: Guest[];
    /** Every customer of the restaurant, who can be added to the day */
    customers: Customer[];
    /** The saved random guests, which can be added to any day */
    presets: Guest[];
    recipes: GuestRecipe[];
    /** The ingredients recipes can be asked to contain or not contain */
    ingredients: {uuid: string, name: string}[];
    /** How many recipes have each tag */
    tag_counts: Record<string, number>;
}

export const state: {
    apiUrl: string,
    /** The restaurant's current day, as Y-m-d */
    today: string,
    /** The day whose guestlist is shown, as Y-m-d */
    date: string,
    guestlist: Guestlist,
    /** The uuid of the guest or preset open in its modal, or null when creating */
    editing: {guest: string | null},
    /** Whether the guest modal is for a guest on the list, or for a saved random guest */
    guestKind: 'guest' | 'preset',
    /** The random guests suggested for the shown day, which are added once confirmed */
    suggestion: SuggestedGuest[],
} = {
    apiUrl: '',
    today: '',
    date: '',
    guestlist: {date: '', groups: [], unassigned: [], customers: [], presets: [], recipes: [], ingredients: [], tag_counts: {}},
    editing: {guest: null},
    guestKind: 'guest',
    suggestion: [],
};

/** Shows a guestlist the server sent */
export function setGuestlist(guestlist: Guestlist): void {
    state.guestlist = guestlist;
    state.date = guestlist.date;
    renderDate();
    renderGroups();
    renderSidebar();
    renderPresets();
}

/**
 * Posts to the guestlist api, showing the guestlist of the shown day it responds with
 * @param path The path after the guestlist url
 * @param payload The parameters, as json, which can move a group to another day with a date
 * @return The response data, or null when the request failed
 */
export async function postGuestlist(path: string, payload: Record<string, unknown> = {}): Promise<any | null> {
    try {
        const response = await postOnce(`${state.apiUrl}${path}`, JSON.stringify({date: state.date, ...payload}));
        if (!response?.ok) return null;

        response.announce();
        setGuestlist(response.data);
        return response.data;
    } catch {
        // The error has already been shown to the user
        return null;
    }
}
