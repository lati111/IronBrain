<?php

namespace App\Service\DnD\Restaurant;

use App\Enum\DnD\Restaurant\EquipmentCategory;
use App\Enum\DnD\Restaurant\EquipmentStage;
use App\Enum\DnD\Restaurant\WorkStation;
use App\Models\DnD\Restaurant\Boost;
use App\Models\DnD\Restaurant\Conversion;
use App\Models\DnD\Restaurant\Cooker;
use App\Models\DnD\Restaurant\Employee;
use App\Models\DnD\Restaurant\Equipment;
use App\Models\DnD\Restaurant\Ingredient;
use App\Models\DnD\Restaurant\Meal;
use App\Models\DnD\Restaurant\PileIngredient;
use App\Models\DnD\Restaurant\Recipe;
use App\Models\DnD\Restaurant\RecipeCategory;
use App\Models\DnD\Restaurant\RecipeEquipment;
use App\Models\DnD\Restaurant\RecipeIngredient;
use App\Models\DnD\Restaurant\Restaurant;
use App\Models\DnD\Restaurant\ServedMeal;
use App\Models\DnD\Restaurant\Storage;
use App\Models\DnD\Restaurant\StorageIngredient;
use App\Models\DnD\Restaurant\Work;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;

/**
 * Builds the state of the restaurant's service as shown on the service page: its clock and kitchen, its staff and
 * work areas, and the orders being served
 */
class ServiceStateService
{
    /** @var string A portion that is still being plated */
    public const string PLATE_PLATING = 'plating';
    /** @var string A plated portion that can be served */
    public const string PLATE_READY = 'ready';
    /** @var string A portion set aside for a table, that has not been taken there yet */
    public const string PLATE_PLANNED = 'planned';
    /** @var string A portion on its way to its table */
    public const string PLATE_SERVING = 'serving';

    public function __construct(
        private readonly KitchenService $kitchenService,
        private readonly EquipmentService $equipmentService,
        private readonly InventoryService $inventoryService,
        private readonly BoostService $boostService,
        private readonly WorkStateService $workStateService,
        private readonly OrderService $orderService,
        private readonly SkipService $skipService,
        private readonly EventService $eventService,
        private readonly PlatingService $platingService,
    ) {
    }

    /**
     * Gets the full service state: the kitchen, its staff and work areas, and the orders being served
     * @param Restaurant $restaurant The restaurant
     * @return array The service state
     */
    public function getState(Restaurant $restaurant): array
    {
        return $this->getKitchen($restaurant)
            + $this->workStateService->describe($restaurant)
            + ['orders' => $this->orderService->describeOrders($restaurant)]
            // What happens next, which the clock can be moved forward to
            + ['events' => $this->skipService->getEvents($restaurant)]
            // What happened, which every player can follow
            + ['log' => $this->eventService->describe($restaurant)]
            // How many changes the restaurant has seen, which a refresh sends along to learn whether anything changed
            + ['version' => $restaurant->state_version];
    }

    /**
     * Builds the state of the restaurant's kitchen: its clock, the cookers, the other equipment, the recipes that can
     * be planned and the meals being made
     * @param Restaurant $restaurant The restaurant to build the state for
     * @return array The kitchen state
     */
    private function getKitchen(Restaurant $restaurant): array
    {
        // Meals that finished cooking since the clock last moved release their cooking equipment first
        $this->kitchenService->settleFinishedMeals($restaurant);

        $now = $restaurant->getNow();
        $equipment = Equipment::where('restaurant_uuid', $restaurant->uuid)->orderBy('name')->get();
        $meals = Meal::where('restaurant_uuid', $restaurant->uuid)->with('Recipe.RecipeMeals.RequiredRecipe', 'Moves')->orderBy('created_at')->get();
        $ingredients = $this->describeIngredients($restaurant);

        return [
            'clock' => [
                'date' => $now->format('Y-m-d'),
                'time' => $now->format('H:i'),
                'opening_time' => substr($restaurant->opening_time, 0, 5),
                'closing_time' => substr($restaurant->closing_time, 0, 5),
                'shift_total' => $restaurant->shift_total,
                'reputation' => $restaurant->reputation,
            ],
            'ingredients' => $ingredients,
            // The boosts that can be activated, and those active now
            'boosts' => $this->describeBoosts($restaurant),
            'active_boosts' => $this->boostService->describeActive($restaurant, $now),
            'conversions' => $this->describeConversions($restaurant, $ingredients),
            'recipes' => $this->describeRecipes($restaurant, $ingredients, $equipment),
            // Every piece of a cooker holds one meal at a time
            'cookers' => Cooker::where('restaurant_uuid', $restaurant->uuid)->orderBy('name')->get()
                ->map(fn (Cooker $cooker) => [
                    'uuid' => $cooker->uuid,
                    'name' => $cooker->name,
                    'type' => $cooker->type->value,
                    'type_label' => $cooker->type->label(),
                    'slots' => $cooker->amount,
                ])->values()->all(),
            // The cooker modifiers a meal can be cooked with, by the type of cooker they go on and the type they make it
            'modifiers' => $equipment->filter(fn (Equipment $piece) => $piece->category === EquipmentCategory::COOKER_MODIFIER)
                ->map(fn (Equipment $piece) => [
                    'uuid' => $piece->uuid,
                    'name' => $piece->name,
                    'from' => $piece->modifier_from?->value,
                    'to' => $piece->modifier_to?->value,
                    'to_label' => $piece->modifier_to?->label(),
                    'clean' => $this->equipmentService->getCleanAmount($piece),
                ])->values()->all(),
            'equipment' => $equipment
                ->map(function (Equipment $piece) {
                    $total = $this->inventoryService->getTotalStock($piece);
                    return [
                        'uuid' => $piece->uuid,
                        'name' => $piece->name,
                        'category_label' => $piece->category->label(),
                        'cleaning_time' => $piece->getCleaningTime(),
                        'amount' => $total,
                        'in_use' => $piece->amount_in_use,
                        'dirty' => $piece->amount_dirty,
                        'clean' => $this->equipmentService->getCleanAmount($piece, $total),
                    ];
                })->values()->all(),
            'meals' => $meals->map(fn (Meal $meal) => $this->describeMeal($meal, $now))->values()->all(),
            'plates' => $this->describePlates($restaurant, $now),
            // Whether plating gives speed from the plating skill, instead of quality
            'swift_plating' => (bool) $restaurant->swift_plating,
            // Null while nothing is being moved or plated
            'serving_progress' => $this->getServingProgress($restaurant),
        ];
    }

    //| Kitchen

    /**
     * Describes the boosts that can be activated
     * @param Restaurant $restaurant The restaurant
     * @return array The boosts
     */
    private function describeBoosts(Restaurant $restaurant): array
    {
        return Boost::where('restaurant_uuid', $restaurant->uuid)->orderBy('name')->get()
            ->map(fn (Boost $boost) => [
                'uuid' => $boost->uuid,
                'name' => $boost->name,
                // What it can be activated on, of the Boost::TARGET constants
                'targets' => $boost->targets ?? [],
                'speed_bonus' => $boost->speed_bonus,
                'minutes_off' => $boost->minutes_off,
                'quality_bonus' => $boost->quality_bonus,
                'fresh_for_bonus' => $boost->fresh_for_bonus,
                'duration' => $boost->duration,
            ])->values()->all();
    }

    /**
     * Describes the conversions that can be done in the prep area, with how much of the input is stored
     * @param Restaurant $restaurant The restaurant
     * @param array $ingredients The ingredients, as given by describeIngredients
     * @return array The conversions
     */
    private function describeConversions(Restaurant $restaurant, array $ingredients): array
    {
        return Conversion::where('restaurant_uuid', $restaurant->uuid)->with(['Input', 'Output'])->get()
            ->map(function (Conversion $conversion) use ($ingredients) {
                $input = collect($ingredients)->firstWhere('uuid', $conversion->input_uuid);
                return [
                    'uuid' => $conversion->uuid,
                    'input_name' => $conversion->Input->name,
                    'output_name' => $conversion->Output->name,
                    'output_amount' => $conversion->output_amount,
                    'minutes' => $conversion->minutes,
                    'available' => $input !== null ? $this->getAvailable($input) : 0,
                ];
            })
            ->sortBy(fn (array $conversion) => [$conversion['input_name'], $conversion['output_name']])->values()->all();
    }

    /**
     * Describes the recipes that can be planned, with the ingredients and equipment to choose from for each
     * @param Restaurant $restaurant The restaurant
     * @param array $ingredients The ingredients, as given by describeIngredients
     * @param Collection<Equipment> $equipment The restaurant's equipment
     * @return array The recipes
     */
    private function describeRecipes(Restaurant $restaurant, array $ingredients, Collection $equipment): array
    {
        $sales = $restaurant->getSalePrices();
        $clean = $equipment->mapWithKeys(fn (Equipment $piece) => [$piece->uuid => $this->equipmentService->getCleanAmount($piece)]);

        return Recipe::where('restaurant_uuid', $restaurant->uuid)->with(['RecipeCategories', 'RecipeEquipment', 'RecipeIngredients'])->orderBy('name')->get()
            ->map(fn (Recipe $recipe) => [
                'uuid' => $recipe->uuid,
                // The base recipe a variant is of, which it is listed under
                'parent_uuid' => $recipe->parent_uuid,
                'name' => $recipe->name,
                // What kind of recipe it is, such as a meal or drink, which the menu is split by
                'type' => $recipe->type,
                'category' => $recipe->category,
                'on_menu' => $recipe->on_menu,
                'tags' => $recipe->getTags(),
                // What it is ordered at, which is its sale price while it is on sale
                'price' => $sales[$recipe->uuid] ?? $recipe->price,
                'base_price' => $recipe->price,
                'on_sale' => isset($sales[$recipe->uuid]),
                'prep_time' => $recipe->prep_time,
                'cooking_time' => $recipe->cooking_time,
                // Ingredients taken by category, with the ingredients of that category to choose from
                'categories' => $recipe->RecipeCategories->map(fn (RecipeCategory $link) => [
                    'category' => $link->category,
                    'amount' => $link->amount,
                    'options' => collect($ingredients)->where('category', $link->category)
                        ->map(fn (array $ingredient) => $this->describeIngredientOption($ingredient))->values()->all(),
                ])->values()->all(),
                // Ingredients taken outright, with the variants of each that can be used instead
                'ingredients' => $recipe->RecipeIngredients
                    ->map(fn (RecipeIngredient $link) => [$link, collect($ingredients)->firstWhere('uuid', $link->ingredient_uuid)])
                    ->filter(fn (array $pair) => $pair[1] !== null)
                    ->map(fn (array $pair) => [
                        'ingredient_uuid' => $pair[1]['uuid'],
                        'amount' => $pair[0]->amount,
                        'options' => collect([$pair[1]])
                            ->concat(collect($ingredients)->where('parent_uuid', $pair[1]['uuid']))
                            ->map(fn (array $ingredient) => $this->describeIngredientOption($ingredient))->values()->all(),
                    ])->values()->all(),
                // The type of cooker it needs, or null for any
                'cooker_type' => $recipe->cooker_type?->value,
                // The equipment it takes, with the variants of it that can be used instead
                'equipment' => $recipe->RecipeEquipment
                    ->map(fn (RecipeEquipment $link) => [$link, $equipment->firstWhere('uuid', $link->equipment_uuid)])
                    ->filter(fn (array $pair) => $pair[1] !== null)
                    ->map(fn (array $pair) => [
                        'equipment_uuid' => $pair[1]->uuid,
                        'stage' => $pair[0]->stage->value,
                        'amount' => $pair[0]->amount,
                        'options' => collect([$pair[1]])
                            ->concat($equipment->filter(fn (Equipment $piece) => $piece->parent_uuid === $pair[1]->uuid))
                            ->map(fn (Equipment $piece) => ['uuid' => $piece->uuid, 'name' => $piece->name, 'clean' => $clean[$piece->uuid] ?? 0])
                            ->values()->all(),
                    ])->values()->all(),
            ])->values()->all();
    }

    /**
     * Describes an ingredient as an option a recipe can be made with
     * @param array $ingredient The ingredient, as given by describeIngredients
     * @return array The option
     */
    private function describeIngredientOption(array $ingredient): array
    {
        return [
            'uuid' => $ingredient['uuid'],
            'name' => $ingredient['name'],
            'available' => $this->getAvailable($ingredient),
            'quality' => $ingredient['quality'],
        ];
    }

    /**
     * Gets how much of an ingredient can be used: what is stored, and what is in the pile
     * @param array $ingredient The ingredient, as given by describeIngredients
     * @return float The amount
     */
    private function getAvailable(array $ingredient): float
    {
        return round($ingredient['stored'] + $ingredient['pile'], 2);
    }

    /**
     * Describes the restaurant's ingredients for the service panel: how much of each is in the storage spaces, and
     * how much is in the pile of ingredients brought in during service
     * @param Restaurant $restaurant The restaurant
     * @return array The ingredients
     */
    private function describeIngredients(Restaurant $restaurant): array
    {
        $stored = StorageIngredient::query()
            ->join(Storage::TABLE_NAME, Storage::TABLE_NAME . '.uuid', '=', StorageIngredient::TABLE_NAME . '.storage_uuid')
            ->where(Storage::TABLE_NAME . '.restaurant_uuid', $restaurant->uuid)
            ->groupBy(StorageIngredient::TABLE_NAME . '.ingredient_uuid')
            ->selectRaw(StorageIngredient::TABLE_NAME . '.ingredient_uuid, SUM(' . StorageIngredient::TABLE_NAME . '.amount) as amount')
            ->pluck('amount', 'ingredient_uuid');
        $pile = PileIngredient::where('restaurant_uuid', $restaurant->uuid)->pluck('amount', 'ingredient_uuid');

        return Ingredient::where('restaurant_uuid', $restaurant->uuid)->orderBy('name')->get()
            ->map(fn (Ingredient $ingredient) => [
                'uuid' => $ingredient->uuid,
                'name' => $ingredient->name,
                'category' => $ingredient->category,
                'parent_uuid' => $ingredient->parent_uuid,
                'quality' => $ingredient->quality,
                'icon' => $ingredient->icon !== null ? asset('img/' . $ingredient->icon) : null,
                'stored' => round((float) ($stored[$ingredient->uuid] ?? 0), 2),
                'pile' => round((float) ($pile[$ingredient->uuid] ?? 0), 2),
            ])->values()->all();
    }

    //| Meals & plates

    /**
     * Describes a meal as shown in the kitchen, with its timers relative to the restaurant's current time
     * @param Meal $meal The meal
     * @param Carbon $now The restaurant's current time
     * @return array The meal
     */
    private function describeMeal(Meal $meal, Carbon $now): array
    {
        $status = $meal->getStatusAt($now);

        return [
            'uuid' => $meal->uuid,
            'recipe_uuid' => $meal->recipe_uuid,
            'name' => $meal->Recipe->name,
            // What other recipes can take this meal by
            'recipe_category' => $meal->Recipe->category,
            'status' => $status,
            // Whether a cook is still moving it to or from its cooker, which cooking or cooling off waits for
            'moving' => $meal->Moves->isNotEmpty(),
            'moving_minutes_left' => $meal->Moves->isNotEmpty() ? Minutes::display($meal->Moves->first()->getRemaining()) : null,
            'prep_time' => $meal->Recipe->prep_time,
            'cooker_uuid' => $meal->cooker_uuid,
            'cooker_slot' => $meal->cooker_slot,
            'cooking_minutes_left' => $status === Meal::STATUS_COOKING && $meal->cooking_ends_at !== null ? $this->minutesUntil($now, $meal->cooking_ends_at) : null,
            'cooking_progress' => $status === Meal::STATUS_COOKING ? $this->getCookingProgress($meal) : null,
            // How fast it is being worked on, where 1 is normal, while it is prepped or cooking
            'speed' => $this->getMealSpeed($meal, $status, $now),
            'expires_in_minutes' => $meal->expires_at !== null ? $this->minutesUntil($now, $meal->expires_at) : null,
            'spoiled' => $meal->isSpoiledAt($now),
            ...$this->describeAge($meal, $now),
            // A hot or cold meal that is waiting to be served can be put back in a cooker
            'reheatable' => $status === Meal::STATUS_SERVING && $meal->Recipe->temperature !== null && !$meal->isSpoiledAt($now),
            'reheating' => $status === Meal::STATUS_COOKING && $meal->reheat_minutes !== null,
            'portions_left' => $meal->portions_left,
            // The quality it is served at once rolled, and what each stage added to it so far
            'quality' => $meal->getServedQuality(),
            'quality_roll' => $meal->quality,
            'quality_stages' => $meal->getQualityStages(),
            'quality_sources' => $meal->getQualitySources(),
            // The difficulty its true quality has to meet, and whether it fell short so it can't be served
            'difficulty' => $meal->getDifficulty(),
            'substandard' => $meal->isSubstandard(),
            // A finished meal without a quality yet asks for it
            'finished' => $meal->isFinishedAt($now),
            // Other meals still to be put in while it is being prepared, with how many portions of each
            'missing_meals' => in_array($meal->status, [Meal::STATUS_PLANNED, Meal::STATUS_PREPPED], true)
                ? array_map(fn (array $missing) => [
                    'recipe_uuid' => $missing['requirement']->required_recipe_uuid,
                    'category' => $missing['requirement']->category,
                    'name' => $missing['name'],
                    'portions' => $missing['portions'],
                ], $this->kitchenService->getMissingMeals($meal))
                : [],
        ];
    }

    /**
     * Describes how a meal or plated portion has aged at a moment
     * @param Meal|ServedMeal $food The meal or plated portion
     * @param Carbon $now The restaurant's current time
     * @return array How fresh it still is as a share and in minutes, whether it is old and in how many minutes it
     *               becomes so, whether it is hot or cold, how much of that is left as a share and in minutes, and
     *               whether it is lukewarm
     */
    private function describeAge(Meal|ServedMeal $food, Carbon $now): array
    {
        $freshness = $food->getFreshness($now);
        $heat = $food->getHeat($now);
        $old = $food->isOldAt($now);
        $servableUntil = $food->finished_at?->copy()->addHours($food->Recipe->servable_for);

        return [
            'freshness' => $freshness,
            'fresh_minutes_left' => $freshness > 0 ? Minutes::display($freshness * ($food->Recipe->fresh_for + $food->fresh_for_bonus)) : null,
            'old' => $old,
            'old_in_minutes' => !$old && $servableUntil !== null && $food->Recipe->servable_for > 0 ? $this->minutesUntil($now, $servableUntil) : null,
            'temperature' => $food->Recipe->temperature,
            'heat' => $heat,
            'heat_minutes_left' => $heat !== null && $heat > 0 ? Minutes::display($heat * $food->Recipe->temperature_for) : null,
            'lukewarm' => $food->isLukewarmAt($now),
        ];
    }

    /**
     * Gets how far along a cooking meal is, from 0 when it went in to 1 when it is done
     * @param Meal $meal The meal
     * @return float The progress
     */
    private function getCookingProgress(Meal $meal): float
    {
        $total = $meal->getCookingTime();
        if ($total <= 0) {
            return 1.0;
        }

        return round(min(1, max(0, $meal->cooking_progress / $total)), 4);
    }

    /**
     * Gets how fast a meal is worked on in the stage it is in: prep while planned, cooking once prepped
     * @param Meal $meal The meal
     * @param string $status The meal's status now
     * @param Carbon $now The restaurant's current time
     * @return float|null The speed, where 1 is normal, or null when it isn't being worked on
     */
    private function getMealSpeed(Meal $meal, string $status, Carbon $now): ?float
    {
        $stage = match ($status) {
            Meal::STATUS_PLANNED => EquipmentStage::PREP,
            Meal::STATUS_PREPPED, Meal::STATUS_COOKING => EquipmentStage::COOKING,
            default => null,
        };

        return $stage !== null ? $this->boostService->getMealSpeed($meal, $stage, $now, $this->boostService->getBoosts($meal->getRestaurant(), $now)) : null;
    }

    /**
     * Describes the plated portions that are not served yet: being plated, ready, planned for a table or being brought
     * @param Restaurant $restaurant The restaurant
     * @param Carbon $now The restaurant's current time
     * @return array The plated portions
     */
    private function describePlates(Restaurant $restaurant, Carbon $now): array
    {
        $plates = ServedMeal::where('restaurant_uuid', $restaurant->uuid)
            ->where(fn ($query) => $query->whereNull('order_item_uuid')
                ->orWhereHas('OrderItem', fn ($item) => $item->whereNull('served_at')))
            ->with('Recipe')->orderBy('created_at')->get();
        $trips = Work::where('restaurant_uuid', $restaurant->uuid)->where('station', WorkStation::WAITING->value)
            ->whereIn('served_meal_uuid', $plates->pluck('uuid'))->with('Carrier')->get()->keyBy('served_meal_uuid');

        $jobs = Work::where('restaurant_uuid', $restaurant->uuid)->where('station', WorkStation::PLATING->value)
            ->whereIn('served_meal_uuid', $plates->pluck('uuid'))->get()->keyBy('served_meal_uuid');
        $swift = (bool) $restaurant->swift_plating;
        $pace = $this->platingService->getPlaters(Employee::where('restaurant_uuid', $restaurant->uuid)->get())
            ->map(fn (Employee $plater) => $this->platingService->getPace($plater, $swift))->max();

        return $plates->map(function (ServedMeal $plate) use ($now, $trips, $jobs, $pace) {
            $job = $jobs->get($plate->uuid);
            $trip = $trips->get($plate->uuid);
            $trip = $trip?->Carrier ?? $trip;

            return [
                'uuid' => $plate->uuid,
                'recipe_uuid' => $plate->recipe_uuid,
                'name' => $plate->Recipe->name,
                'status' => $this->getPlateStatus($plate, $trip),
                // Estimated at the pace of the fastest plater, and unknown while nobody plates
                'plating_minutes_left' => $job !== null && $pace > 0 ? Minutes::display($job->getRemaining() / $pace) : null,
                'quality' => $plate->quality,
                'quality_stages' => $plate->quality_stages,
                'expires_in_minutes' => $plate->expires_at !== null ? $this->minutesUntil($now, $plate->expires_at) : null,
                'spoiled' => $plate->isSpoiledAt($now),
                // How long it stays servable in total, which the time until it is old is a part of
                'servable_minutes' => $plate->Recipe->servable_for * 60,
                ...$this->describeAge($plate, $now),
            ];
        })->values()->all();
    }

    /**
     * Gets what is happening to a plated portion
     * @param ServedMeal $plate The plated portion
     * @param Work|null $trip The job of the trip that brings it to its table, if it is on one
     * @return string The status: plating, ready, planned when set for a table or serving once its trip is under way
     */
    private function getPlateStatus(ServedMeal $plate, ?Work $trip): string
    {
        if (!$plate->isPlated()) {
            return $plate->order_item_uuid !== null ? self::PLATE_PLANNED : self::PLATE_PLATING;
        }
        if ($plate->order_item_uuid === null) {
            return self::PLATE_READY;
        }

        return $trip !== null && ($trip->employee_uuid !== null || $trip->progress > 0) ? self::PLATE_SERVING : self::PLATE_PLANNED;
    }

    /**
     * Gets how far along all the moving and plating that is queued is
     * @param Restaurant $restaurant The restaurant
     * @return float|null The progress from 0 to 1, or null when nothing is queued
     */
    private function getServingProgress(Restaurant $restaurant): ?float
    {
        $jobs = Work::where('restaurant_uuid', $restaurant->uuid)
            ->whereIn('station', [WorkStation::MOVING->value, WorkStation::PLATING->value])->get();
        $total = $jobs->sum('work');

        return $total > 0 ? round($jobs->sum('progress') / $total, 4) : null;
    }

    /**
     * Gets how many minutes are left until a moment, rounded for showing
     * @param Carbon $now The restaurant's current time
     * @param Carbon $moment The moment
     * @return int The minutes left
     */
    private function minutesUntil(Carbon $now, Carbon $moment): int
    {
        return Minutes::until($now, $moment);
    }
}
