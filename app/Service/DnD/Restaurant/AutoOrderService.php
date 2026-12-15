<?php

namespace App\Service\DnD\Restaurant;

use App\Enum\DnD\Restaurant\KitchenPreference;
use App\Enum\DnD\Restaurant\SalesPreference;
use App\Models\DnD\Restaurant\Customer;
use App\Models\DnD\Restaurant\Meal;
use App\Models\DnD\Restaurant\Order;
use App\Models\DnD\Restaurant\OrderItem;
use App\Models\DnD\Restaurant\Recipe;
use App\Models\DnD\Restaurant\Restaurant;
use App\Models\DnD\Restaurant\ServedMeal;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use InvalidArgumentException;

class AutoOrderService
{
    /** @var int The satisfaction a portion is rated at best, which a customer tips the most for */
    public const int MAX_SATISFACTION = 5;

    /** @var int The chance in percent that a part of an auto-order is wanted, when it has none set */
    public const int DEFAULT_CHANCE = 100;

    /** @var int The chance in percent that a customer who prefers the kitchen picks from what is in it */
    private const int KITCHEN_CHANCE = 75;

    /** @var int The chance in percent that a customer who ignores the kitchen picks from what is in it anyway */
    private const int IGNORED_KITCHEN_CHANCE = 50;

    /** @var int How many items of a group are aimed to be of meals that aren't in the kitchen, so it isn't overwhelmed */
    private const int OFF_KITCHEN_TARGET = 2;

    /** @var int How many minutes a table may wait for an order with a meal that wasn't in the kitchen */
    public const int COOKING_WAIT_OFFSET = 30;

    /** @var int The chance in percent that a customer who mildly prefers sales picks from what is on sale */
    private const int MILD_SALE_CHANCE = 10;

    /** @var int The chance in percent per percent off that a customer who prefers sales picks from what is on sale */
    private const int SALE_CHANCE_PER_PERCENT = 5;

    /** @var int The least chance in percent that a customer who prefers sales picks from what is on sale */
    private const int MIN_SALE_CHANCE = 10;

    /** @var int The most chance in percent that a customer who prefers sales picks from what is on sale */
    private const int MAX_SALE_CHANCE = 60;

    /** @var float Leeway for rounding when checking a cost against a budget */
    private const float MARGIN = 0.001;

    /**
     * Places what the customers in the group of an order have set to order by themselves, adding it to the
     * order. The customers choose from criteria themselves, while a set recipe or a recommendation is left to the one
     * taking the order, so those stay on the customer until they are resolved
     * @param Order $order The order that is being taken
     * @param Restaurant $restaurant The restaurant
     * @param Carbon $at When the order is taken, in the restaurant's time
     * @return bool|null Whether everyone in the group ordered by themselves with nothing left to decide, or null when
     *                   nobody did
     */
    public function placeOrders(Order $order, Restaurant $restaurant, Carbon $at): ?bool
    {
        $customers = $order->getMembers()->get();
        $ordering = $customers->filter(fn (Customer $customer) => !empty($customer->auto_order));
        if ($ordering->isEmpty()) {
            return null;
        }

        $recipes = Recipe::where('restaurant_uuid', $restaurant->uuid)->with('Ingredients')->get();
        $sales = $restaurant->getSalePrices();
        $prepared = $this->getPreparedRecipes($restaurant, $at);

        // Besides one, the group may order a meal that isn't in the kitchen for everyone who is open to it
        $limit = 1 + $customers->filter(fn (Customer $customer) => $customer->kitchen_preference !== KitchenPreference::ALWAYS)->count();
        $off = 0;

        foreach ($ordering as $customer) {
            // What they want is rolled once, and a part they don't want is dropped for good
            $customer->auto_order = array_values(array_filter($customer->auto_order, fn (array $option) => $this->wants($option)));

            [$chosen, $unfilled, $cooking, $added] = $this->chooseRecipes($customer, $recipes, $sales, $prepared, $off, $limit);
            // A first try that leaves an option unfilled ran out of budget, so the second favours the cheaper recipes
            if ($unfilled !== []) {
                [$chosen, $unfilled, $cooking, $added] = $this->chooseRecipes($customer, $recipes, $sales, $prepared, $off, $limit, true);
            }
            $off += $added;
            if ($cooking) {
                $order->wait_offset = max($order->wait_offset, self::COOKING_WAIT_OFFSET);
            }
            foreach ($chosen as $recipe) {
                $this->addItem($order, $customer, $recipe, $sales);
            }

            // What nothing fits is left to the one taking the order, who can suggest something else or take it off
            $left = array_values(array_filter($customer->auto_order, fn (array $option) => $this->isForOrderTaker($option)));
            $left = array_merge($left, $unfilled);
            $customer->auto_order = $left === [] ? null : $left;
            $customer->save();
        }

        return $ordering->count() === $customers->count() && $ordering->every(fn (Customer $customer) => $customer->auto_order === null);
    }

    /**
     * Resolves a part of a customer's auto-order that was left to the one taking the order: it is ordered as the recipe
     * they picked, or taken off when it couldn't be accepted. Another recipe than the one asked for costs the service a
     * point of service, two for a substitute that is only of the same type, and taking it off costs a point of satisfaction
     * @param Order $order The order that is being taken
     * @param Restaurant $restaurant The restaurant
     * @param Customer $customer The customer the part is of
     * @param int $index The place of the part in their auto-order
     * @param Recipe|null $recipe The recipe they picked, or null to take it off
     * @throws InvalidArgumentException Thrown when the part is no longer waiting, or the recipe isn't one they accept,
     *                                  which includes substitutes for a part that doesn't allow them
     */
    public function resolveOption(Order $order, Restaurant $restaurant, Customer $customer, int $index, ?Recipe $recipe): void
    {
        $option = $customer->auto_order[$index] ?? null;
        if ($option === null || $customer->table_uuid !== $order->table_uuid || $customer->table_group !== $order->group || $order->status !== Order::STATUS_TAKEN) {
            throw new InvalidArgumentException('That part of the order is no longer waiting');
        }

        $recipes = Recipe::where('restaurant_uuid', $restaurant->uuid)->with('Ingredients')->get();
        $sales = $restaurant->getSalePrices();

        if ($recipe === null) {
            $order->removals++;
        } else {
            [$food, $tips] = $this->getSpent($order, $customer);
            $substitute = $this->getSubstitutes($customer, $option, $recipes, $sales, $food, $tips)->contains('uuid', $recipe->uuid);
            if (!$substitute && !$this->getCandidates($customer, $option, $recipes)->contains('uuid', $recipe->uuid)) {
                throw new InvalidArgumentException($recipe->name . ' is not something ' . $customer->name . ' accepts');
            }
            if (!$this->affordable($customer, $recipe, $option, $sales, $food, $tips)) {
                throw new InvalidArgumentException($recipe->name . ' is over the budget of ' . $customer->name);
            }

            $this->addItem($order, $customer, $recipe, $sales);
            if ($substitute) {
                $order->substitutions += $this->getSubstitutePenalty($option, $recipe, $recipes);
            } elseif ($this->costsQuality($option, $recipe)) {
                $order->substitutions++;
            }
        }

        $left = $customer->auto_order;
        unset($left[$index]);
        $customer->auto_order = $left === [] ? null : array_values($left);
        $customer->save();

        $order->recalculate($restaurant->getNow());
        $order->save();
    }

    /**
     * Describes what is left to decide in the auto-orders of the customers in the group of an order
     * @param Order $order The order
     * @param Restaurant $restaurant The restaurant
     * @return array[] The parts, each with the customer, its place in their auto-order, what they ask for, the
     *                 recipes that can be picked for it and, when there are none, the reason why and the substitutes
     *                 that can be suggested instead
     */
    public function describePending(Order $order, Restaurant $restaurant): array
    {
        $customers = $order->getMembers()->whereNotNull('auto_order')->get();
        if ($customers->isEmpty()) {
            return [];
        }

        $recipes = Recipe::where('restaurant_uuid', $restaurant->uuid)->with('Ingredients')->get();
        $sales = $restaurant->getSalePrices();

        $pending = [];
        foreach ($customers as $customer) {
            [$food, $tips] = $this->getSpent($order, $customer);
            foreach ($customer->auto_order as $index => $option) {
                $choices = $this->getChoices($customer, $option, $recipes, $sales, $food, $tips);
                $pending[] = [
                    'customer_uuid' => $customer->uuid,
                    'customer_name' => $customer->getShownName(),
                    'index' => $index,
                    'recipe_uuid' => $option['recipe_uuid'] ?? null,
                    'recommendation' => (bool) ($option['recommendation'] ?? false),
                    'type' => $option['type'] ?? null,
                    'categories' => $option['categories'] ?? [],
                    'forbidden_categories' => $option['forbidden_categories'] ?? [],
                    'tags' => $option['tags'] ?? [],
                    'forbidden_tags' => $option['forbidden_tags'] ?? [],
                    'ingredients' => $option['ingredients'] ?? [],
                    'forbidden_ingredients' => $option['forbidden_ingredients'] ?? [],
                    'choices' => $this->getCandidates($customer, $option, $recipes)
                        ->map(fn (Recipe $recipe) => ['uuid' => $recipe->uuid, 'name' => $recipe->name, 'price' => $sales[$recipe->uuid] ?? $recipe->price, 'penalty' => $this->costsQuality($option, $recipe),
                            'over_budget' => !$this->affordable($customer, $recipe, $option, $sales, $food, $tips)])
                        ->values()->all(),
                    'substitutes' => $this->getSubstitutes($customer, $option, $recipes, $sales, $food, $tips)
                        ->map(fn (Recipe $recipe) => ['uuid' => $recipe->uuid, 'name' => $recipe->name, 'price' => $sales[$recipe->uuid] ?? $recipe->price,
                            'penalty' => $this->getSubstitutePenalty($option, $recipe, $recipes), 'over_budget' => !$this->affordable($customer, $recipe, $option, $sales, $food, $tips)])
                        ->values()->all(),
                'reason' => $choices->isEmpty() ? $this->getImpossibleReason($customer, $option, $recipes) : null,
                ];
            }
        }

        return $pending;
    }

    /**
     * Has a group that can't be given anything to order give up on it: what they asked for is taken off, which costs a
     * point of satisfaction each, so the group asks for the bill and leaves unsatisfied. Only done when everyone in the
     * group has an auto-order and none of its parts can be ordered, not even as a substitute
     * @param Order $order The order that is being taken
     * @param Restaurant $restaurant The restaurant
     * @return bool Whether the group gave up
     */
    public function giveUp(Order $order, Restaurant $restaurant): bool
    {
        $customers = $order->getMembers()->get();
        $pending = $this->describePending($order, $restaurant);
        if ($pending === [] || $order->Items()->where('round', $order->round)->exists() || $customers->whereNull('auto_order')->isNotEmpty() || collect($pending)->contains(fn (array $part) => $part['reason'] === null || in_array(false, array_column($part['substitutes'], 'over_budget'), true))) {
            return false;
        }

        $order->removals += count($pending);
        foreach ($customers as $customer) {
            $customer->auto_order = null;
            $customer->save();
        }

        return true;
    }

    /**
     * Explains why nothing can be picked for a part of an auto-order
     * @param Customer $customer The customer
     * @param array $option The part of their auto-order
     * @param Collection<int, Recipe> $recipes The recipes of the restaurant
     * @return string The reason
     */
    private function getImpossibleReason(Customer $customer, array $option, Collection $recipes): string
    {
        if (empty($option['recommendation'])) {
            if ($recipes->firstWhere('uuid', $option['recipe_uuid']) === null) return 'That recipe is no longer on the menu';

            return $this->getCandidates($customer, $option, $recipes)->isEmpty() ? 'They refuse to eat that' : 'Nothing on the menu fits within their budget';
        }

        if ($this->getCandidates($customer, $option, $recipes)->isEmpty()) {
            return 'Nothing on the menu fits what they ask for';
        }

        return 'Nothing on the menu fits within their budget';
    }

    /**
     * Gets the recipes that fit a part of an auto-order, whatever they cost: the recipe asked for, along with its
     * variants when variants are accepted and the recipes of its category when substitutes are. A recommendation can be
     * any recipe that fits what it asks for
     * @param Customer $customer The customer
     * @param array $option The part of their auto-order
     * @param Collection<int, Recipe> $recipes The recipes of the restaurant
     * @return Collection<int, Recipe> The recipes that fit, over budget ones included
     */
    private function getCandidates(Customer $customer, array $option, Collection $recipes): Collection
    {
        if (!empty($option['recommendation'])) {
            return $recipes->filter(fn (Recipe $recipe) => $customer->ordersRecipe($recipe) && $this->matches($recipe, $option))->values();
        }

        $asked = $recipes->firstWhere('uuid', $option['recipe_uuid']);
        if ($asked === null) {
            return collect();
        }

        return $recipes->filter(fn (Recipe $recipe) => $customer->ordersRecipe($recipe) && ($recipe->uuid === $asked->uuid
            || (!empty($option['accepts_variants']) && $recipe->parent_uuid === $asked->uuid)
            || (!empty($option['accepts_substitutes']) && !empty($asked->category) && $recipe->category === $asked->category)))->values();
    }

    /**
     * Gets the recipes that can be picked for a part of an auto-order: the ones that fit it and that the customer can
     * still pay for, within the budget of the part and of their order
     * @param Customer $customer The customer
     * @param array $option The part of their auto-order
     * @param Collection<int, Recipe> $recipes The recipes of the restaurant
     * @param array<string, float> $sales The sale prices, keyed by recipe uuid
     * @param float $food What they already ordered this round, without tips
     * @param float $tips What they would already tip for it
     * @return Collection<int, Recipe> The recipes to choose from
     */
    private function getChoices(Customer $customer, array $option, Collection $recipes, array $sales, float $food, float $tips): Collection
    {
        return $this->getCandidates($customer, $option, $recipes)
            ->filter(fn (Recipe $recipe) => $this->affordable($customer, $recipe, $option, $sales, $food, $tips))->values();
    }

    /**
     * Gets what a customer already has on the order this round
     * @param Order $order The order
     * @param Customer $customer The customer
     * @return array{0: float, 1: float} What they ordered without tips, and what they would tip for it
     */
    private function getSpent(Order $order, Customer $customer): array
    {
        $prices = $order->Items()->where('round', $order->round)->where('customer_uuid', $customer->uuid)->pluck('price');

        return [(float) $prices->sum(), (float) $prices->sum(fn ($price) => $this->getMaxTip($customer, (float) $price))];
    }

    /**
     * Checks whether ordering a recipe for a part of an auto-order costs the service a point of quality. A variant of
     * the recipe asked for is an option on the menu in its own right, so it costs nothing
     * @param array $option The part of the auto-order
     * @param Recipe $recipe The recipe that is ordered for it
     * @return bool Whether it is another recipe than the one asked for, and not a variant of it
     */
    private function costsQuality(array $option, Recipe $recipe): bool
    {
        $asked = $option['recipe_uuid'] ?? null;
        if (empty($asked) || $asked === $recipe->uuid) {
            return false;
        }

        return empty($option['accepts_variants']) || $recipe->parent_uuid !== $asked;
    }

    /**
     * Checks whether a part of an auto-order is left to the one taking the order
     * @param array $option The part of the auto-order
     * @return bool Whether it is a set recipe or a recommendation
     */
    private function isForOrderTaker(array $option): bool
    {
        return !empty($option['recipe_uuid']) || !empty($option['recommendation']);
    }

    /**
     * Adds a portion of a recipe to an order for a customer, at its sale price
     * @param Order $order The order
     * @param Customer $customer The customer it is for
     * @param Recipe $recipe The recipe
     * @param array<string, float> $sales The sale prices, keyed by recipe uuid
     */
    private function addItem(Order $order, Customer $customer, Recipe $recipe, array $sales): void
    {
        $item = new OrderItem();
        $item->order_uuid = $order->uuid;
        $item->round = $order->round;
        $item->recipe_uuid = $recipe->uuid;
        $item->customer_uuid = $customer->uuid;
        $item->name = $recipe->name;
        $item->price = $sales[$recipe->uuid] ?? $recipe->price;
        $item->save();
    }

    /**
     * Checks whether a customer can pay for a recipe, within the budget of the option and what is left of their own
     * @param Customer $customer The customer
     * @param Recipe $recipe The recipe
     * @param array $option The option it is for
     * @param array<string, float> $sales The sale prices, keyed by recipe uuid
     * @param float $food What they already ordered, without tips
     * @param float $tips What they would already tip for it
     * @param float $reserve What they keep back for the options after this one
     * @return bool Whether it fits
     */
    private function affordable(Customer $customer, Recipe $recipe, array $option, array $sales, float $food, float $tips, float $reserve = 0): bool
    {
        $price = $sales[$recipe->uuid] ?? $recipe->price;
        $tip = $this->getMaxTip($customer, $price);
        $spent = $price + min($tip, $customer->tip_cap);
        $total = $food + $price + min($tips + $tip, $customer->tip_cap) + $reserve;

        if (($option['budget'] ?? null) !== null && $spent > $option['budget'] + self::MARGIN) return false;

        return $customer->budget === null || $total <= $customer->budget + self::MARGIN;
    }

    /**
     * Rolls whether a customer wants a part of their auto-order this time
     * @param array $option The part of the auto-order
     * @return bool Whether they want it, which is always so without a chance
     */
    private function wants(array $option): bool
    {
        return random_int(1, 100) <= ($option['chance'] ?? self::DEFAULT_CHANCE);
    }

    /**
     * Chooses the recipes a customer orders from criteria, going through their options in order. When keeping a reserve,
     * each option keeps back what the cheapest of the options after it costs, so the customer gets as many of them as
     * their budget allows. An option that nothing fits within its budget, or within what is left of the customer's own,
     * is given back as a recommendation
     * @param Customer $customer The customer
     * @param Collection<int, Recipe> $recipes The recipes of the restaurant
     * @param array<string, float> $sales The sale prices, keyed by recipe uuid
     * @param array<string, bool> $prepared The recipes that are already cooking or cooked, keyed by recipe uuid
     * @param int $off How many items of the group's order are already of meals that aren't in the kitchen
     * @param int $limit How many of them the group may have, after which only what is in the kitchen is picked
     * @param bool $keepReserve Whether each option keeps back what the options after it cost at least
     * @return array{0: Recipe[], 1: array[], 2: bool, 3: int} The recipes to order, the options nothing fit, whether a
     *                                                         customer who prefers the kitchen picked a recipe that isn't
     *                                                         in it, and how many of the recipes aren't in the kitchen
     */
    private function chooseRecipes(Customer $customer, Collection $recipes, array $sales, array $prepared, int $off, int $limit, bool $keepReserve = false): array
    {
        $chosen = [];
        $unfilled = [];
        $cooking = false;
        $added = 0;
        $food = 0.0;
        $tips = 0.0;

        $options = array_values(array_filter($customer->auto_order, fn (array $option) => !$this->isForOrderTaker($option)));
        foreach ($options as $index => $option) {
            $reserve = 0.0;
            foreach ($keepReserve ? array_slice($options, $index + 1) : [] as $later) {
                $reserve += $this->getCheapestCost($customer, $later, $recipes, $sales) ?? 0.0;
            }

            $candidates = $recipes->filter(fn (Recipe $recipe) => $customer->ordersRecipe($recipe) && $this->matches($recipe, $option))
                ->filter(fn (Recipe $recipe) => $this->affordable($customer, $recipe, $option, $sales, $food, $tips, $reserve));
            if ($customer->kitchen_preference === KitchenPreference::ALWAYS || $off + $added >= $limit) {
                $candidates = $candidates->filter(fn (Recipe $recipe) => isset($prepared[$recipe->uuid]));
            }
            if ($candidates->isEmpty()) {
                $unfilled[] = array_merge($option, ['recommendation' => true]);
                continue;
            }

            $candidates = $this->preferKitchen($customer, $candidates, $prepared, $off + $added >= self::OFF_KITCHEN_TARGET);
            $candidates = $this->preferSales($customer, $candidates, $sales);
            // Every recipe that fits is as likely as the next, whatever it costs
            $recipe = $candidates->random();
            $cooking = $cooking || ($customer->kitchen_preference === KitchenPreference::PREFERS && !isset($prepared[$recipe->uuid]));

            $added += isset($prepared[$recipe->uuid]) ? 0 : 1;

            $price = $sales[$recipe->uuid] ?? $recipe->price;
            $food += $price;
            $tips += $this->getMaxTip($customer, $price);
            $chosen[] = $recipe;
        }

        return [$chosen, $unfilled, $cooking, $added];
    }

    /**
     * Gets the recipes that can be suggested for a part of an auto-order nothing fits, when it accepts substitutes. They
     * are of the same type as what was asked for, without anything the customer refuses, those of the same category
     * first, but not necessarily of the tags and ingredients they wanted
     * @param Customer $customer The customer
     * @param array $option The part of their auto-order
     * @param Collection<int, Recipe> $recipes The recipes of the restaurant
     * @param array<string, float> $sales The sale prices, keyed by recipe uuid
     * @param float $food What they already ordered this round, without tips
     * @param float $tips What they would already tip for it
     * @return Collection<int, Recipe> The recipes, over budget ones included, none unless the part accepts substitutes
     *                                  and nothing fits it
     */
    private function getSubstitutes(Customer $customer, array $option, Collection $recipes, array $sales, float $food, float $tips): Collection
    {
        if (empty($option['accepts_substitutes']) || $this->getChoices($customer, $option, $recipes, $sales, $food, $tips)->isNotEmpty()) {
            return collect();
        }

        $wanted = $this->getSubstituteWanted($option, $recipes);
        if ($wanted === null) {
            return collect();
        }

        $criteria = array_merge($wanted, ['categories' => []]);

        return $recipes->filter(fn (Recipe $recipe) => $customer->ordersRecipe($recipe) && $this->matches($recipe, $criteria))
            ->sortBy(fn (Recipe $recipe) => $this->getSubstitutePenalty($option, $recipe, $recipes))->values();
    }

    /**
     * Gets what a substitute costs the service: a point when it is of the same type and category, two when only of the
     * same type
     * @param array $option The part of the auto-order
     * @param Recipe $recipe The substitute
     * @param Collection<int, Recipe> $recipes The recipes of the restaurant
     * @return int The points of service it costs
     */
    private function getSubstitutePenalty(array $option, Recipe $recipe, Collection $recipes): int
    {
        return $this->matches($recipe, $this->getSubstituteWanted($option, $recipes) ?? []) ? 1 : 2;
    }

    /**
     * Gets the type and categories a substitute is of, along with what they refuse, without the tags and ingredients
     * they wanted. For a set recipe that is its type and category
     * @param array $option The part of the auto-order
     * @param Collection<int, Recipe> $recipes The recipes of the restaurant
     * @return array|null The criteria, or null when the recipe asked for is no longer on the menu
     */
    private function getSubstituteWanted(array $option, Collection $recipes): ?array
    {
        if (!empty($option['recommendation'])) {
            return array_merge($option, ['tags' => [], 'ingredients' => []]);
        }

        $asked = $recipes->firstWhere('uuid', $option['recipe_uuid'] ?? null);
        if ($asked === null) {
            return null;
        }

        return ['type' => $asked->type, 'categories' => empty($asked->category) ? [] : [mb_strtolower($asked->category)]];
    }

    /**
     * Narrows the recipes that fit down to those in the kitchen, when the customer rolls to pick from them. Who prefers
     * the kitchen rolls more often than who ignores it, and a group that has enough meals out of the kitchen always does
     * @param Customer $customer The customer
     * @param Collection<int, Recipe> $candidates The recipes that fit
     * @param array<string, bool> $prepared The recipes that are already cooking or cooked, keyed by recipe uuid
     * @param bool $crowded Whether the group already has as many meals out of the kitchen as it is aimed to
     * @return Collection<int, Recipe> The recipes in the kitchen, or all of them when there are none or they don't roll
     */
    private function preferKitchen(Customer $customer, Collection $candidates, array $prepared, bool $crowded): Collection
    {
        $chance = $crowded ? 100 : match ($customer->kitchen_preference) {
            KitchenPreference::PREFERS => self::KITCHEN_CHANCE,
            KitchenPreference::IGNORES => self::IGNORED_KITCHEN_CHANCE,
            default => 0,
        };
        if (random_int(1, 100) > $chance) {
            return $candidates;
        }

        $inKitchen = $candidates->filter(fn (Recipe $recipe) => isset($prepared[$recipe->uuid]));

        return $inKitchen->isEmpty() ? $candidates : $inKitchen;
    }

    /**
     * Narrows the recipes that fit down to those on sale, when a customer rolls to pick from them. Who prefers sales
     * rolls with five times the percentage off of the best sale, between the least and the most chance
     * @param Customer $customer The customer
     * @param Collection<int, Recipe> $candidates The recipes that fit
     * @param array<string, float> $sales The sale prices, keyed by recipe uuid
     * @return Collection<int, Recipe> The recipes on sale, or all of them when there are none or they don't roll
     */
    private function preferSales(Customer $customer, Collection $candidates, array $sales): Collection
    {
        $onSale = $candidates->filter(fn (Recipe $recipe) => isset($sales[$recipe->uuid]));
        if ($onSale->isEmpty()) {
            return $candidates;
        }

        $percentOff = $onSale->max(fn (Recipe $recipe) => ($recipe->price - $sales[$recipe->uuid]) / $recipe->price * 100);
        $chance = match ($customer->sales_preference) {
            SalesPreference::GREATLY => 100,
            SalesPreference::PREFERS => max(self::MIN_SALE_CHANCE, min(self::MAX_SALE_CHANCE, self::SALE_CHANCE_PER_PERCENT * $percentOff)),
            SalesPreference::MILDLY => self::MILD_SALE_CHANCE,
            default => 0,
        };

        return random_int(1, 100) <= $chance ? $onSale : $candidates;
    }

    /**
     * Gets what the cheapest recipe that fits an option costs a customer, tip included
     * @param Customer $customer The customer
     * @param array $option The option
     * @param Collection<int, Recipe> $recipes The recipes of the restaurant
     * @param array<string, float> $sales The sale prices, keyed by recipe uuid
     * @return float|null The cost, or null when nothing fits the option on its own
     */
    private function getCheapestCost(Customer $customer, array $option, Collection $recipes, array $sales): ?float
    {
        $costs = $recipes->filter(fn (Recipe $recipe) => $customer->ordersRecipe($recipe) && $this->matches($recipe, $option) && $this->affordable($customer, $recipe, $option, $sales, 0, 0))
            ->map(function (Recipe $recipe) use ($customer, $sales) {
                $price = $sales[$recipe->uuid] ?? $recipe->price;
                return $price + min($this->getMaxTip($customer, $price), $customer->tip_cap);
            });

        return $costs->isEmpty() ? null : $costs->min();
    }

    /**
     * Checks whether a recipe meets all the criteria of an option
     * @param Recipe $recipe The recipe
     * @param array $option The option, with a type and lists of categories, tags and ingredient names it wants and of
     *                      each it refuses. The recipe has one of the categories, and all of the tags and ingredients
     * @return bool Whether the recipe fits
     */
    private function matches(Recipe $recipe, array $option): bool
    {
        if (!empty($option['type']) && mb_strtolower($recipe->type) !== mb_strtolower($option['type'])) {
            return false;
        }

        $category = mb_strtolower((string) $recipe->category);
        $categories = $option['categories'] ?? [];
        if (!empty($categories) && !in_array($category, $categories, true)) {
            return false;
        }

        if (in_array($category, $option['forbidden_categories'] ?? [], true)) {
            return false;
        }

        $tags = $recipe->getAllTags();
        if (!empty(array_intersect($option['forbidden_tags'] ?? [], $tags)) || !empty(array_diff($option['tags'] ?? [], $tags))) {
            return false;
        }

        $ingredients = $recipe->Ingredients->map(fn ($ingredient) => mb_strtolower($ingredient->name))->all();

        return empty(array_intersect($option['forbidden_ingredients'] ?? [], $ingredients))
            && empty(array_diff($option['ingredients'] ?? [], $ingredients));
    }

    /**
     * Gets the most a customer tips for a portion, when they rate it as well as can be
     * @param Customer $customer The customer
     * @param float $price What the portion costs
     * @return float The tip, in whole bits
     */
    private function getMaxTip(Customer $customer, float $price): float
    {
        return ceil($price * $customer->tip_rate / 100 * (self::MAX_SATISFACTION - $customer->tip_expectation + 1));
    }

    /**
     * Gets the recipes with a meal that is already cooking or cooked, or a plate that is waiting to be brought
     * @param Restaurant $restaurant The restaurant
     * @param Carbon $at The restaurant's current time
     * @return array<string, bool> The recipes, keyed by recipe uuid
     */
    private function getPreparedRecipes(Restaurant $restaurant, Carbon $at): array
    {
        $statuses = [Meal::STATUS_COOKING, Meal::STATUS_DONE, Meal::STATUS_SERVING];
        $meals = Meal::where('restaurant_uuid', $restaurant->uuid)->whereIn('status', $statuses)->where('portions_left', '>', 0)->get()
            ->reject(fn (Meal $meal) => $meal->isSpoiledAt($at))->pluck('recipe_uuid');
        $plates = ServedMeal::where('restaurant_uuid', $restaurant->uuid)->whereNull('order_item_uuid')->get()
            ->reject(fn (ServedMeal $plate) => $plate->expires_at !== null && $at->gte($plate->expires_at))->pluck('recipe_uuid');

        return $meals->concat($plates)->mapWithKeys(fn (string $uuid) => [$uuid => true])->all();
    }
}
