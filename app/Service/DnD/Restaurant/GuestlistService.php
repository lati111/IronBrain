<?php

namespace App\Service\DnD\Restaurant;

use App\Enum\DnD\Restaurant\GuestPhase;
use App\Enum\DnD\Restaurant\OrderMeal;
use App\Enum\DnD\Restaurant\VisitStage;
use App\Models\DnD\Restaurant\Customer;
use App\Models\DnD\Restaurant\Event;
use App\Models\DnD\Restaurant\Guest;
use App\Models\DnD\Restaurant\GuestGroup;
use App\Models\DnD\Restaurant\GuestPreset;
use App\Models\DnD\Restaurant\Recipe;
use App\Models\DnD\Restaurant\OrderItem;
use App\Models\DnD\Restaurant\Restaurant;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class GuestlistService
{
    public function __construct(
        private readonly EventService $eventService,
    ) {
    }

    /** How long after opening the morning phase starts, in minutes */
    public const int MORNING_DELAY = 30;

    /** The chance in percent that a guest stays on for lunch or another meal, when none is set */
    public const int DEFAULT_MEAL_CHANCE = 0;

    /** The time the lunch rush starts, as H:i */
    public const string LUNCH_START = '11:50';

    /** The time the last of the lunch rush arrives, as H:i */
    public const string LUNCH_LAST_ARRIVAL = '12:45';

    /** The time the afternoon starts, as H:i */
    public const string AFTERNOON_START = '13:15';

    /** How long before closing nobody arrives anymore, in minutes */
    public const int LAST_ARRIVAL_MARGIN = 30;

    /** How long before a customer leaves they count as leaving soon, in minutes */
    public const int LEAVING_SOON_MINUTES = 30;

    /** The format the times of a customer's visit are kept in */
    public const string VISIT_FORMAT = 'Y-m-d H:i:s';

    /** @var string[] The lists an option of an auto-order has */
    private const array OPTION_LISTS = ['categories', 'forbidden_categories', 'tags', 'forbidden_tags', 'ingredients', 'forbidden_ingredients'];

    /**
     * Describes the groups on the guestlist of a day, ordered by phase, each with its guests and what they order
     * @param Restaurant $restaurant The restaurant
     * @param string|null $date The day to describe the guestlist of, as Y-m-d, or null for the restaurant's current day
     * @return array The groups
     */
    public function describeGroups(Restaurant $restaurant, ?string $date = null): array
    {
        $today = $restaurant->getNow()->format('Y-m-d');

        return GuestGroup::where('restaurant_uuid', $restaurant->uuid)->whereDate('date', $date ?? $today)->with(['Guests.Preset', 'Guests.Customer'])->get()
            ->sortBy(fn (GuestGroup $group) => [array_search($group->phase, GuestPhase::all()), $group->arrives_at?->getTimestamp() ?? 0])
            ->map(fn (GuestGroup $group) => [
                'uuid' => $group->uuid,
                'date' => $group->date->format('Y-m-d'),
                'phase' => $group->phase,
                // When the group arrives during service, which is only known once the service is running
                'arrives_at' => $group->arrives_at?->format('H:i'),
                // Whether the group was already sent to the entrance on the restaurant's current day
                'added' => $group->added_at?->format('Y-m-d') === $today,
                'guests' => $this->describeGuests($group->Guests),
            ])->values()->all();
    }

    /**
     * Describes the guests of a day that are not in a group
     * @param Restaurant $restaurant The restaurant
     * @param string $date The day, as Y-m-d
     * @return array The guests, ordered by phase and then name
     */
    public function describeUnassigned(Restaurant $restaurant, string $date): array
    {
        return $this->describeGuests(Guest::where('restaurant_uuid', $restaurant->uuid)->whereNull('group_uuid')->whereDate('date', $date)
            ->with(['Preset', 'Customer'])->get());
    }

    /**
     * Describes the customers of a restaurant, who can be put on the guestlist. Temporary customers of random guests are left out
     * @param Restaurant $restaurant The restaurant
     * @return array The customers, ordered by name
     */
    public function describeCustomers(Restaurant $restaurant): array
    {
        return Customer::where('restaurant_uuid', $restaurant->uuid)->whereNull('guest_uuid')->orderBy('name')->get()
            ->map(fn (Customer $customer) => ['uuid' => $customer->uuid] + $this->describePerson($customer))->values()->all();
    }

    /**
     * Describes the saved random guests of a restaurant
     * @param Restaurant $restaurant The restaurant
     * @return array The presets, ordered by name
     */
    public function describePresets(Restaurant $restaurant): array
    {
        return GuestPreset::where('restaurant_uuid', $restaurant->uuid)->orderBy('name')->get()
            ->map(fn (GuestPreset $preset) => [
                'uuid' => $preset->uuid,
                'phases' => $preset->phases ?? GuestPhase::all(),
                'rarity' => $preset->rarity,
            ] + $this->describePerson($preset) + $this->describeOrder($preset))->values()->all();
    }

    /**
     * Clears the guestlist of the restaurant's current day, and of any day before it, once its service is over. Random
     * guest presets and the guestlists of later days are kept
     * @param Restaurant $restaurant The restaurant
     */
    public function clearGuestlist(Restaurant $restaurant): void
    {
        $date = $restaurant->date->format('Y-m-d');

        Guest::where('restaurant_uuid', $restaurant->uuid)->whereDate('date', '<=', $date)->delete();
        GuestGroup::where('restaurant_uuid', $restaurant->uuid)->whereDate('date', '<=', $date)->delete();
    }

    /**
     * Keeps the order of a guest that is a customer on the customer, so it is the same the next time they are listed
     * @param Guest $guest The guest
     */
    public function rememberOrder(Guest $guest): void
    {
        if ($guest->customer_uuid === null) return;

        $customer = $guest->Customer;
        $customer->guest_order = [
            'budget' => $guest->budget,
            'kitchen_preference' => $guest->kitchen_preference,
            'sales_preference' => $guest->sales_preference,
            'menu_preference' => $guest->menu_preference,
            'auto_order' => $guest->auto_order,
            'meals' => $guest->meals,
            'manual_order' => $guest->manual_order,
            'stay_min' => $guest->stay_min,
            'stay_max' => $guest->stay_max,
            'extension_min' => $guest->extension_min,
            'extension_max' => $guest->extension_max,
            'max_stay' => $guest->max_stay,
        ];
        $customer->save();
    }

    /**
     * Gives a guest that is a customer the order the customer was last listed with
     * @param Guest $guest The guest, who has their customer set
     */
    public function recallOrder(Guest $guest): void
    {
        $order = $guest->Customer->guest_order;
        if ($order === null) return;

        $guest->budget = $order['budget'];
        $guest->kitchen_preference = $order['kitchen_preference'] ?? $guest->kitchen_preference;
        $guest->sales_preference = $order['sales_preference'] ?? $guest->sales_preference;
        $guest->menu_preference = $order['menu_preference'] ?? $guest->menu_preference;
        $guest->auto_order = $order['auto_order'];
        $guest->meals = $order['meals'];
        $guest->manual_order = $order['manual_order'];
        foreach (['stay_min', 'stay_max', 'extension_min', 'extension_max'] as $field) {
            $guest->$field = $order[$field] ?? $guest->$field;
        }
        $guest->max_stay = $order['max_stay'] ?? $guest->max_stay;
    }

    /**
     * Counts how many recipes have each tag, inherited ones included, which the tags are suggested from
     * @param Restaurant $restaurant The restaurant
     * @return array<string, int> The number of recipes, keyed by tag
     */
    public function countTags(Restaurant $restaurant): array
    {
        $counts = [];
        foreach (Recipe::where('restaurant_uuid', $restaurant->uuid)->with('Ingredients')->get() as $recipe) {
            foreach ($recipe->getAllTags() as $tag) {
                $counts[$tag] = ($counts[$tag] ?? 0) + 1;
            }
        }

        arsort($counts);
        return $counts;
    }

    /**
     * Sends a group to the entrance, where its guests wait to be seated. A guest that is a customer already at the
     * restaurant stays where they are. They keep the order they have set, which is placed once their order is taken.
     * When the group is more than one customer, they wait at the entrance as a party that is seated together
     * @param Restaurant $restaurant The restaurant
     * @param GuestGroup $group The group
     * @param Carbon|null $at When they arrive, or null for the restaurant's current time
     * @return int How many guests arrived, counting each of the customers a random guest arrives as
     */
    public function addGroup(Restaurant $restaurant, GuestGroup $group, ?Carbon $at = null): int
    {
        $at ??= $restaurant->getNow();

        return DB::transaction(function () use ($restaurant, $group, $at) {
            $guests = $group->Guests()->with(['Preset', 'Customer'])->get();
            $party = $guests->sum('quantity') > 1 ? $group->uuid : null;
            foreach ($guests as $guest) {
                $this->arrive($restaurant, $guest, $at, $party);
            }

            $group->added_at = $at;
            $group->save();

            $size = $guests->sum('quantity');
            $first = $guests->first();
            $this->eventService->log($restaurant, $size > 1 ? sprintf('Party of %d arrives', $size) : EventService::CUSTOMER_TAG . ' arrives', $size > 1 || $first === null ? null : Event::SUBJECT_CUSTOMER,
                $size > 1 || $first === null ? null : ($first->customer_uuid ?? Customer::where('guest_uuid', $first->uuid)->value('uuid')), $at);

            return $guests->sum('quantity');
        });
    }

    /**
     * Strikes a group from the guestlist before it arrives, so its guests never come
     * @param GuestGroup $group The group, which must not have arrived yet
     */
    public function strikeGroup(GuestGroup $group): void
    {
        DB::transaction(function () use ($group) {
            $group->Guests()->delete();
            $group->delete();
        });
    }

    /**
     * Has the groups of the restaurant's current day wait to arrive again, so a service run again on the same day gets
     * its guests. Their arrival times are kept
     * @param Restaurant $restaurant The restaurant
     */
    public function resetArrivals(Restaurant $restaurant): void
    {
        GuestGroup::where('restaurant_uuid', $restaurant->uuid)->whereDate('date', $restaurant->getNow()->format('Y-m-d'))->update(['added_at' => null]);
    }

    /**
     * Sends the groups that are due to the entrance. Guests that are not in a group are put in one first, and the
     * groups that have no arrival time yet are given one
     * @param Restaurant $restaurant The restaurant
     */
    public function admitArrivals(Restaurant $restaurant): void
    {
        $now = $restaurant->getNow();
        $date = $now->format('Y-m-d');

        DB::transaction(function () use ($restaurant, $now, $date) {
            $loose = Guest::where('restaurant_uuid', $restaurant->uuid)->whereNull('group_uuid')->whereDate('date', $date)->get();
            foreach ($loose as $guest) {
                $group = new GuestGroup();
                $group->restaurant_uuid = $restaurant->uuid;
                $group->date = $date;
                $group->phase = $guest->phase;
                $group->save();

                $guest->group_uuid = $group->uuid;
                $guest->save();
            }

            $this->scheduleArrivals($restaurant, $date);

            $due = GuestGroup::where('restaurant_uuid', $restaurant->uuid)->whereDate('date', $date)
                ->whereNull('added_at')->where('arrives_at', '<=', $now)->orderBy('arrives_at')->get();
            foreach ($due as $group) {
                $this->addGroup($restaurant, $group, $group->arrives_at);
            }
        });
    }

    /**
     * Lists the groups that are still to arrive on the restaurant's current day
     * @param Restaurant $restaurant The restaurant
     * @return array The events, each with a label and the moment the group arrives at, in the restaurant's time
     */
    public function getArrivals(Restaurant $restaurant): array
    {
        $now = $restaurant->getNow();

        return GuestGroup::where('restaurant_uuid', $restaurant->uuid)->whereDate('date', $now->format('Y-m-d'))
            ->whereNull('added_at')->where('arrives_at', '>', $now)->with('Guests')->get()
            ->map(function (GuestGroup $group) {
                $size = $group->Guests->sum('quantity');
                return ['label' => $size > 1 ? sprintf('Party of %d arrives', $size) : 'A guest arrives', 'at' => $group->arrives_at];
            })->all();
    }

    /**
     * Gives the groups of a day that have no arrival time one. The opening phase arrives at opening time, all at once.
     * The groups of every other phase arrive spread out over it, at random moments that are staggered rather than
     * piled up. Nobody arrives later than the last arrival margin before closing, or before the restaurant's current time
     * @param Restaurant $restaurant The restaurant
     * @param string $date The day, as Y-m-d
     */
    private function scheduleArrivals(Restaurant $restaurant, string $date): void
    {
        $unscheduled = GuestGroup::where('restaurant_uuid', $restaurant->uuid)->whereDate('date', $date)->whereNull('arrives_at')->get();
        foreach ($unscheduled->groupBy('phase') as $phase => $groups) {
            [$start, $end] = $this->getPhaseWindow($restaurant, $date, $phase);
            $start = $start->max($restaurant->getNow());
            $end = $end->max($start);
            $minutes = max(0, intdiv($end->getTimestamp() - $start->getTimestamp(), 60));

            $slot = 0;
            foreach ($groups->shuffle() as $group) {
                $group->arrives_at = $phase === GuestPhase::OPENING
                    ? $start
                    : $start->copy()->addMinutes((int) floor(($slot + random_int(0, 999) / 1000) / $groups->count() * $minutes));
                $group->save();
                $slot++;
            }
        }
    }

    /**
     * Gets the stretch of a day in which the groups of a phase arrive
     * @param Restaurant $restaurant The restaurant
     * @param string $date The day, as Y-m-d
     * @param string $phase One of the GuestPhase constants
     * @return Carbon[] The first and last moment, in the restaurant's time. Both are the same for the opening phase
     */
    public function getPhaseWindow(Restaurant $restaurant, string $date, string $phase): array
    {
        $opening = Carbon::parse($date . ' ' . $restaurant->opening_time);
        $last = Carbon::parse($date . ' ' . $restaurant->closing_time)->subMinutes(self::LAST_ARRIVAL_MARGIN);

        $starts = [
            GuestPhase::OPENING => $opening,
            GuestPhase::MORNING => $opening->copy()->addMinutes(self::MORNING_DELAY),
            GuestPhase::LUNCH_RUSH => Carbon::parse($date . ' ' . self::LUNCH_START),
            GuestPhase::AFTERNOON => Carbon::parse($date . ' ' . self::AFTERNOON_START),
        ];
        $ends = [
            GuestPhase::OPENING => $opening,
            GuestPhase::MORNING => $starts[GuestPhase::LUNCH_RUSH],
            GuestPhase::LUNCH_RUSH => Carbon::parse($date . ' ' . self::LUNCH_LAST_ARRIVAL),
            GuestPhase::AFTERNOON => $last,
        ];

        // A day too short for a phase leaves it arriving at the last moment there is
        $start = $starts[$phase]->min($last);
        return [$start, $ends[$phase]->min($last)->max($start)];
    }

    /**
     * Describes guests, where a random guest is described by their preset
     * @param Collection<int, Guest> $guests The guests, with their preset and customer loaded
     * @return array The guests, ordered by phase and then name
     */
    private function describeGuests(Collection $guests): array
    {
        return $guests->sortBy([
            fn (Guest $a, Guest $b) => array_search($a->phase, GuestPhase::all()) <=> array_search($b->phase, GuestPhase::all()),
            fn (Guest $a, Guest $b) => strcasecmp($this->getPerson($a)->name, $this->getPerson($b)->name),
        ])
            ->map(fn (Guest $guest) => [
                'uuid' => $guest->uuid,
                'group_uuid' => $guest->group_uuid,
                'phase' => $guest->phase,
                'customer_uuid' => $guest->customer_uuid,
                'random' => $guest->preset_uuid !== null,
                'quantity' => $guest->quantity,
            ] + $this->describePerson($this->getPerson($guest)) + $this->describeOrder($this->getOrder($guest)))
            ->values()->all();
    }

    /**
     * Gets who a guest is: the customer, or the preset of a random guest
     * @param Guest $guest The guest
     * @return Customer|GuestPreset The model holding the name and tips
     */
    private function getPerson(Guest $guest): Customer|GuestPreset
    {
        return $guest->customer_uuid !== null ? $guest->Customer : $guest->Preset;
    }

    /**
     * Gets what a guest orders from: the guest themselves, or the preset of a random guest
     * @param Guest $guest The guest
     * @return Guest|GuestPreset The model holding the budget and order
     */
    private function getOrder(Guest $guest): Guest|GuestPreset
    {
        return $guest->preset_uuid !== null ? $guest->Preset : $guest;
    }

    /**
     * Describes the name and tips of a customer or preset
     * @param Customer|GuestPreset $person The customer or preset
     * @return array The description
     */
    private function describePerson(Customer|GuestPreset $person): array
    {
        return [
            'name' => $person->name,
            'hidden_name' => $person->hidden_name,
            'description' => $person->description,
            'tip_expectation' => $person->tip_expectation,
            'tip_rate' => $person->tip_rate,
            'tip_cap' => $person->tip_cap,
        ];
    }

    /**
     * Describes the budget and order of a guest or preset
     * @param Guest|GuestPreset $order The guest or preset
     * @return array The description
     */
    private function describeOrder(Guest|GuestPreset $order): array
    {
        return [
            'budget' => $order->budget,
            'kitchen_preference' => $order->kitchen_preference,
            'sales_preference' => $order->sales_preference,
            'menu_preference' => $order->menu_preference,
            // Options saved before a list, the chance or the meal existed get it empty, or the default
            'auto_order' => array_map(fn (array $option) => $option + array_fill_keys(self::OPTION_LISTS, []) + ['chance' => AutoOrderService::DEFAULT_CHANCE, 'meal' => OrderMeal::MAIN], $order->auto_order ?? []),
            'meals' => $this->describeMeals($order),
            'manual_order' => $order->manual_order,
            'stay_min' => $order->stay_min,
            'stay_max' => $order->stay_max,
            'extension_min' => $order->extension_min,
            'extension_max' => $order->extension_max,
            'max_stay' => $order->max_stay,
        ];
    }

    /**
     * Describes the budget and chance of the lunch and extended meals of a guest or preset
     * @param Guest|GuestPreset $order The guest or preset
     * @return array The budget and chance of each meal, with the defaults for one that was never set
     */
    private function describeMeals(Guest|GuestPreset $order): array
    {
        $default = ['chance' => self::DEFAULT_MEAL_CHANCE, 'budget' => null];

        return [
            OrderMeal::LUNCH => ($order->meals[OrderMeal::LUNCH] ?? []) + $default,
            OrderMeal::EXTENDED => ($order->meals[OrderMeal::EXTENDED] ?? []) + $default,
        ];
    }

    /**
     * Sends a guest to the entrance and gives them the order they have set. A customer that is already at the
     * restaurant stays where they are, while a random guest arrives as as many new customers as their quantity each
     * time, so they can be at the restaurant several times at once
     * @param Restaurant $restaurant The restaurant
     * @param Guest $guest The guest
     * @param Carbon $now When they arrive, in the restaurant's time
     * @param string|null $party The uuid of the group they arrive as a party with, or null when they arrive alone
     */
    private function arrive(Restaurant $restaurant, Guest $guest, Carbon $now, ?string $party): void
    {
        $person = $this->getPerson($guest);
        for ($count = 0; $count < $guest->quantity; $count++) {
            $this->arriveAs($restaurant, $guest, $person, $now, $party);
        }
    }

    /**
     * Gives one customer the order of a guest and sends them to the entrance
     * @param Restaurant $restaurant The restaurant
     * @param Guest $guest The guest
     * @param Customer|GuestPreset $person The customer the guest is, or the preset a new customer is made from
     * @param Carbon $now When they arrive, in the restaurant's time
     * @param string|null $party The uuid of the group they arrive as a party with, or null when they arrive alone
     */
    private function arriveAs(Restaurant $restaurant, Guest $guest, Customer|GuestPreset $person, Carbon $now, ?string $party): void
    {
        if ($guest->customer_uuid !== null) {
            $customer = $person;
            if ($customer->table_uuid === null && $customer->entered_at === null) {
                $customer->entered_at = $now;
            }
        } else {
            $customer = new Customer();
            $customer->restaurant_uuid = $restaurant->uuid;
            $customer->guest_uuid = $guest->uuid;
            $customer->entered_at = $now;
            $customer->name = $person->name;
            $customer->hidden_name = $person->hidden_name;
            $customer->description = $person->description;
            $customer->tip_expectation = $person->tip_expectation;
            $customer->tip_rate = $person->tip_rate;
            $customer->tip_cap = $person->tip_cap;
            $customer->eating_speed = Customer::DEFAULT_EATING_SPEED;
        }

        // A manual order leaves the order to the waiter
        $order = $this->getOrder($guest);
        $customer->budget = $order->budget;
        $customer->kitchen_preference = $order->kitchen_preference;
        $customer->sales_preference = $order->sales_preference;
        $customer->menu_preference = $order->menu_preference;
        $customer->guest_group_uuid = $party;
        // Only the main meal is ordered so far, the others stay on the guest
        $main = array_values(array_filter($order->auto_order ?? [], fn (array $option) => ($option['meal'] ?? OrderMeal::MAIN) === OrderMeal::MAIN));
        $customer->auto_order = $order->manual_order || $main === [] ? null : $main;
        $customer->visit = $this->startVisit($restaurant, $order, $customer->entered_at ?? $now);
        $customer->save();
    }

    /**
     * Describes what a customer plans to do during their visit, for whoever runs the restaurant to see
     * @param Customer $customer The customer
     * @return array|null The visit, or null when the customer isn't on one. It has the time they plan to leave, and
     *                    what they do about staying on: nothing while they are eating, the moment they decide while
     *                    they are done, or the meal they order and when once they stay on. Times are H:i
     */
    public function describeVisit(Customer $customer): ?array
    {
        $visit = $customer->visit;
        if ($visit === null) return null;

        return [
            'stage' => $visit['stage'],
            'ends_at' => Carbon::parse($visit['ends_at'])->format('H:i'),
            'at' => $visit['at'] === null ? null : Carbon::parse($visit['at'])->format('H:i'),
            // The meal they are on, which is a later one once they stayed on
            'meal' => $visit['meal'],
            // Whether anything of their latest round was brought to them, after which they decide on staying on
            'served' => OrderItem::where('customer_uuid', $customer->uuid)->whereNotNull('served_at')
                ->where('served_at', '>=', $visit['since'])->exists(),
        ];
    }

    /**
     * Checks whether a customer leaves within LEAVING_SOON_MINUTES, which is all players get to know of their visit
     * @param Customer $customer The customer
     * @param Carbon $now The restaurant's current time
     * @return bool Whether they are on a visit and plan to leave soon
     */
    public function isLeavingSoon(Customer $customer, Carbon $now): bool
    {
        $visit = $customer->visit;
        return $visit !== null && Carbon::parse($visit['ends_at'])->lte($now->copy()->addMinutes(self::LEAVING_SOON_MINUTES));
    }

    /**
     * Plans the visit of a customer from when they arrive. They stay for a random time within their stay, and never past their
     * longest stay or the restaurant's closing time. What they do from there is up to the VisitService
     * @param Restaurant $restaurant The restaurant
     * @param Guest|GuestPreset $order The guest or preset whose stay and extra meals the customer has
     * @param Carbon $arrived When the customer arrived, in the restaurant's time
     * @return array The visit, with its times as Y-m-d H:i:s
     */
    private function startVisit(Restaurant $restaurant, Guest|GuestPreset $order, Carbon $arrived): array
    {
        $closing = Carbon::parse($arrived->format('Y-m-d') . ' ' . $restaurant->closing_time);
        $hardEnd = $arrived->copy()->addMinutes($order->max_stay)->min($closing);
        $options = $this->describeOrder($order)['auto_order'];

        // A meal without options of its own is ordered from the options of the main meal, unless the guest orders at the table
        $main = array_values(array_filter($options, fn (array $option) => $option['meal'] === OrderMeal::MAIN));
        $meals = [];
        foreach ($this->describeMeals($order) as $meal => $settings) {
            $own = array_values(array_filter($options, fn (array $option) => $option['meal'] === $meal));
            $settings['auto_order'] = $order->manual_order ? [] : ($own ?: $main);
            $meals[$meal] = $settings;
        }

        return [
            'stage' => VisitStage::EATING,
            'since' => $arrived->format(self::VISIT_FORMAT),
            'at' => null,
            'meal' => OrderMeal::MAIN,
            'rolled' => [],
            'extension' => [$order->extension_min, $order->extension_max],
            'ends_at' => $arrived->copy()->addMinutes(random_int($order->stay_min, $order->stay_max))->min($hardEnd)->format(self::VISIT_FORMAT),
            'hard_end' => $hardEnd->format(self::VISIT_FORMAT),
            'meals' => $meals,
        ];
    }
}
