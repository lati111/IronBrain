<?php

namespace App\Service\DnD\Restaurant;

use App\Enum\DnD\Restaurant\EquipmentCategory;
use App\Enum\DnD\Restaurant\EquipmentStage;
use App\Enum\DnD\Restaurant\WorkStation;
use App\Models\DnD\Restaurant\Cooker;
use App\Models\DnD\Restaurant\Event;
use App\Models\DnD\Restaurant\Employee;
use App\Models\DnD\Restaurant\Equipment;
use App\Models\DnD\Restaurant\Ingredient;
use App\Models\DnD\Restaurant\Meal;
use App\Models\DnD\Restaurant\Recipe;
use App\Models\DnD\Restaurant\RecipeEquipment;
use App\Models\DnD\Restaurant\RecipeMeal;
use App\Models\DnD\Restaurant\Restaurant;
use App\Models\DnD\Restaurant\ServedMeal;
use App\Models\DnD\Restaurant\Work;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The meals made in the kitchen, from being planned through prep and cooking to being plated. A meal takes its
 * ingredients when planned, and holds the equipment of each stage while it is in that stage
 */
class KitchenService
{
    public function __construct(
        private readonly InventoryService $inventoryService,
        private readonly BoostService $boostService,
        private readonly EquipmentService $equipmentService,
        private readonly EventService $eventService,
        private readonly PlatingService $platingService,
        private readonly MovingService $movingService,
    ) {
    }

    //| Planning

    /**
     * Plans a meal of a recipe, taking its ingredients from the stacks closest to expiring first, across the storage
     * spaces and the pile of ingredients brought in during service, and putting the equipment used for prepping it in use.
     * Ingredients the recipe takes by category are taken from the ingredient chosen for each
     * @param Restaurant $restaurant The restaurant
     * @param Recipe $recipe The recipe to make
     * @param array<string, Ingredient> $choices The ingredient chosen for each category the recipe takes, keyed by category
     * @param array<string, string> $substitutes The variants to use instead of the prep equipment the recipe takes, as
     *                                          the chosen equipment uuid keyed by the uuid of the recipe's equipment
     * @param array<string, string> $ingredientSubstitutes The variants to use instead of the ingredients the recipe
     *                                                    takes, as the chosen uuid keyed by the recipe's ingredient
     * @return Meal The planned meal
     * @throws InvalidArgumentException Thrown when a category has no fitting ingredient chosen, or too little of an
     *                                  ingredient is stored or of the prep equipment is clean, or a variant isn't one
     */
    public function planMeal(Restaurant $restaurant, Recipe $recipe, array $choices = [], array $substitutes = [], array $ingredientSubstitutes = []): Meal
    {
        return DB::transaction(function () use ($restaurant, $recipe, $choices, $substitutes, $ingredientSubstitutes) {
            // A snapshot, so changing the recipe later doesn't change which equipment this meal holds
            $equipment = $recipe->RecipeEquipment()->get()->map(fn (RecipeEquipment $link) => [
                'equipment_uuid' => $link->equipment_uuid,
                'amount' => $link->amount,
                'stage' => $link->stage->value,
                'container' => $link->container,
            ])->values()->all();

            $equipment = $this->equipmentService->substituteEquipment($restaurant, $equipment, EquipmentStage::PREP, $substitutes);
            $this->equipmentService->useEquipment($restaurant, $equipment, EquipmentStage::PREP);
            $consumed = [];

            // Each ingredient comes from the stacks closest to expiring first, of the variant chosen for it if any
            $used = [];
            foreach ($recipe->RecipeIngredients()->with('Ingredient')->get() as $requirement) {
                $ingredient = $this->getIngredientVariant($restaurant, $requirement->Ingredient, $ingredientSubstitutes[$requirement->ingredient_uuid] ?? null);
                $consumed = array_merge($consumed, $this->inventoryService->takeForCooking($restaurant, $ingredient, $requirement->amount));
                $used[$ingredient->uuid] = $ingredient;
            }

            // Ingredients taken by category come from the ingredient chosen for it
            foreach ($recipe->RecipeCategories as $requirement) {
                $ingredient = $choices[$requirement->category] ?? null;
                if ($ingredient === null || $ingredient->category !== $requirement->category) {
                    throw new InvalidArgumentException('Choose which ' . $requirement->category . ' to use');
                }

                $consumed = array_merge($consumed, $this->inventoryService->takeForCooking($restaurant, $ingredient, $requirement->amount));
                $used[$ingredient->uuid] = $ingredient;
            }

            $meal = new Meal();
            $meal->restaurant_uuid = $restaurant->uuid;
            $meal->recipe_uuid = $recipe->uuid;
            $meal->status = Meal::STATUS_PLANNED;
            $meal->portions_left = max(1, $recipe->portions);
            $meal->consumed = $consumed;
            $meal->equipment = $equipment;
            // Each ingredient used counts once, however much of it is used
            $meal->ingredient_quality = (int) collect($used)->sum('quality');
            $meal->ingredient_difficulty = (int) collect($used)->sum('difficulty');
            $meal->save();

            return $meal;
        });
    }

    /**
     * Gets the ingredient to use for one a recipe takes: the chosen variant of it, or the ingredient itself
     * @param Restaurant $restaurant The restaurant
     * @param Ingredient $ingredient The ingredient the recipe takes
     * @param string|null $chosen The uuid of the chosen variant, if any
     * @return Ingredient The ingredient to use
     * @throws InvalidArgumentException Thrown when the chosen ingredient isn't a variant of it
     */
    private function getIngredientVariant(Restaurant $restaurant, Ingredient $ingredient, ?string $chosen): Ingredient
    {
        if ($chosen === null || $chosen === '' || $chosen === $ingredient->uuid) {
            return $ingredient;
        }

        $variant = Ingredient::where('uuid', $chosen)->where('restaurant_uuid', $restaurant->uuid)->first();
        if ($variant === null || $variant->parent_uuid !== $ingredient->uuid) {
            throw new InvalidArgumentException($variant?->name . ' cannot be used instead of ' . $ingredient->name);
        }

        return $variant;
    }

    /**
     * Cancels or scraps a meal. Only a meal that is just planned gets its ingredients back and its equipment back
     * clean, once it has been prepared the ingredients are wasted and the equipment it still holds becomes dirty
     * @param Restaurant $restaurant The restaurant
     * @param Meal $meal The meal
     * @return bool Whether the ingredients were refunded
     */
    public function cancelMeal(Restaurant $restaurant, Meal $meal): bool
    {
        return DB::transaction(function () use ($restaurant, $meal) {
            $refund = $meal->status === Meal::STATUS_PLANNED;
            if ($refund) {
                $this->inventoryService->putBack($restaurant, $meal->consumed ?? []);
            }

            $this->equipmentService->releaseEquipment($restaurant, $this->equipmentService->getEquipmentInUse($meal), dirty: !$refund);
            // Equipment carried over from meals put in held those meals, so it needs washing either way
            $this->equipmentService->releaseEquipment($restaurant, $this->equipmentService->getCarriedEquipment($meal), dirty: true);
            $meal->delete();
            return $refund;
        });
    }

    //| Prep & cooking

    /**
     * Finishes prepping a planned meal, once the prep area has worked through it. It gains the prep quality of the
     * best employee at prep, and the bonus quality and multiplier of its prep equipment. The prep equipment becomes dirty, except
     * containers, which hold the prepped meal until it cooks. A recipe without cooking time or without a cooker type
     * skips the cooker, and is ready to serve straight away, unless it is still waiting on other meals to be put in
     * @param Restaurant $restaurant The restaurant
     * @param Meal $meal The meal
     * @param Carbon|null $at When the prep finished, in the restaurant's time, or null for now
     * @throws InvalidArgumentException Thrown when the meal isn't planned
     */
    public function finishPrep(Restaurant $restaurant, Meal $meal, ?Carbon $at = null): void
    {
        if ($meal->status !== Meal::STATUS_PLANNED) {
            throw new InvalidArgumentException('Only planned meals can be prepped');
        }

        DB::transaction(function () use ($restaurant, $meal, $at) {
            $this->equipmentService->releaseEquipment($restaurant, $this->equipmentService->filterEquipment($meal, EquipmentStage::PREP, container: false), dirty: true);

            $prepper = Employee::where('restaurant_uuid', $restaurant->uuid)
                ->whereJsonContains('stations', WorkStation::PREP->value)->orderByDesc('prep_quality')->first();
            $meal->prep_quality = (int) $prepper?->prep_quality;
            $meal->quality_sources = [
                ...($meal->quality_sources ?? []),
                'prepper' => $prepper?->name,
                'prep_equipment' => $this->describeEquipment($meal, EquipmentStage::PREP),
            ];
            $meal->prep_equipment_bonus = $this->getEquipmentBonus($meal, EquipmentStage::PREP);
            $meal->prep_multiplier = round($meal->prep_quality * $this->getEquipmentMultiplier($meal, EquipmentStage::PREP), 2);
            $meal->status = Meal::STATUS_PREPPED;
            $meal->save();

            $this->skipCookingIfReady($restaurant, $meal, $at ?? $restaurant->getNow());
        });
    }

    /**
     * Makes a prepped meal that needs no cooking, as it has no cooking time or no cooker type, ready to serve once
     * every other meal it takes has been put in
     * @param Restaurant $restaurant The restaurant
     * @param Meal $meal The meal
     * @param Carbon $now The restaurant's current time
     */
    private function skipCookingIfReady(Restaurant $restaurant, Meal $meal, Carbon $now): void
    {
        $recipe = $meal->getRecipe();
        if ($meal->status === Meal::STATUS_PREPPED && ($recipe->cooking_time <= 0 || $recipe->cooker_type === null) && $this->getMissingMeals($meal) === []) {
            $this->skipCooking($restaurant, $meal, $now);
        }
    }

    /**
     * Makes a prepped meal that needs no cooking ready to serve. Its prep containers are emptied, as they would be
     * into a cooker, and its freshness, age and temperature start counting
     * @param Restaurant $restaurant The restaurant
     * @param Meal $meal The prepped meal
     * @param Carbon $now When it became ready, in the restaurant's time
     */
    private function skipCooking(Restaurant $restaurant, Meal $meal, Carbon $now): void
    {
        $this->equipmentService->releaseEquipment($restaurant, $this->equipmentService->filterEquipment($meal, EquipmentStage::PREP, container: true), dirty: true);
        // Equipment carried over for cooking won't be cooked in
        $this->equipmentService->releaseEquipment($restaurant, $this->equipmentService->getCarriedEquipment($meal), dirty: true);
        $meal->carried_equipment = null;
        $this->applyCookingEquipment($meal);

        $meal->finished_at = $now;
        $meal->cooled_at = $now;
        $meal->expires_at = $meal->getRecipe()->getExpiry($now);
        $meal->status = Meal::STATUS_SERVING;
        $meal->save();
    }

    /**
     * Puts a prepped meal in a cooker, which starts cooking it at the speed of the cooker and its cooking equipment
     * @param Restaurant $restaurant The restaurant
     * @param Meal $meal The meal
     * @param Cooker $cooker The cooker
     * @param int $slot Which piece of the cooker to use, from 1
     * @param array<string, string> $substitutes The variants to use instead of the cooking equipment the recipe takes,
     *                                          as the chosen equipment uuid keyed by the uuid of the recipe's equipment
     * @param Equipment|null $modifier The cooker modifier that makes the cooker act as another type, if one is used
     * @throws InvalidArgumentException Thrown when the meal isn't prepped, still waits on other meals to be put in,
     *                                  the cooker doesn't exist, is full or is of the wrong type for the recipe, the
     *                                  modifier doesn't fit the cooker, or a variant isn't one
     */
    public function cookMeal(Restaurant $restaurant, Meal $meal, Cooker $cooker, int $slot, array $substitutes = [], ?Equipment $modifier = null): void
    {
        if ($meal->status !== Meal::STATUS_PREPPED) {
            throw new InvalidArgumentException('Only prepped meals can be cooked');
        }

        $missing = $this->getMissingMeals($meal);
        if ($missing !== []) {
            throw new InvalidArgumentException(sprintf('%s still needs %s', $meal->getRecipe()->name, $missing[0]['name']));
        }

        $this->checkCooker($cooker, $slot);
        $this->checkCookerType($meal->getRecipe(), $cooker, $modifier);

        DB::transaction(function () use ($restaurant, $meal, $cooker, $slot, $substitutes, $modifier) {
            $this->checkSlotFree($cooker, $slot);

            $meal->equipment = $this->equipmentService->substituteEquipment($restaurant, $meal->equipment ?? [], EquipmentStage::COOKING, $substitutes, $meal->carried_equipment ?? []);
            if ($modifier !== null) {
                $meal->equipment = [...$meal->equipment, [
                    'equipment_uuid' => $modifier->uuid,
                    'amount'         => 1,
                    'stage'          => EquipmentStage::COOKING->value,
                    'container'      => false,
                ]];
            }

            // The cooking equipment goes in use, apart from what was carried over and is in use already, and prep
            // containers are emptied into the cooker and become dirty
            $this->equipmentService->useEquipment($restaurant, $this->equipmentService->withoutCarriedEquipment($meal), EquipmentStage::COOKING);
            $meal->carried_equipment = null;
            $this->equipmentService->releaseEquipment($restaurant, $this->equipmentService->filterEquipment($meal, EquipmentStage::PREP, container: true), dirty: true);

            // Cooking picks up from any progress boosts made while it was prepped, at the speed of the cooker and the
            // cooking equipment
            $meal->status = Meal::STATUS_COOKING;
            $meal->cooker_uuid = $cooker->uuid;
            $meal->cooker_slot = $slot;
            $meal->conversion_rate = $modifier?->getConversionRate() ?? 100.0;
            $this->applyCookingEquipment($meal);
            // Cooking starts once a cook has moved it into the cooker
            if ($this->movingService->queue($restaurant, $meal)) {
                $meal->save();
            } else {
                $this->boostService->reschedule($meal, $restaurant->getNow());
            }
        });
    }

    /**
     * Adds what the cooker and the cooking equipment add to a meal's quality: their bonus quality, and their multiplier
     * on the quality the meal had from prep as true quality
     * @param Meal $meal The meal, with its cooker if it is put in one
     */
    private function applyCookingEquipment(Meal $meal): void
    {
        $stages = $meal->getQualityStages();
        $quality = $stages['prep'] + $stages['prep_equipment'] + $stages['prep_multiplier'];

        $meal->quality_sources = [...($meal->quality_sources ?? []), 'cooking_equipment' => $this->describeEquipment($meal, EquipmentStage::COOKING)];
        $meal->equipment_bonus = $this->getEquipmentBonus($meal, EquipmentStage::COOKING);
        $meal->cooking_multiplier = round($quality * $this->getEquipmentMultiplier($meal, EquipmentStage::COOKING), 2);
    }

    /**
     * Gets the bonus quality the equipment a meal uses in a stage adds. Each piece of equipment counts once, whatever
     * the amount, and the cooker counts for cooking
     * @param Meal $meal The meal, with its cooker if it is cooking
     * @param EquipmentStage $stage The stage
     * @return int The bonus quality
     */
    private function getEquipmentBonus(Meal $meal, EquipmentStage $stage): int
    {
        $uuids = $this->boostService->getStageEquipment($meal, $stage);
        return Equipment::whereIn('uuid', $uuids)->get()->sum(fn (Equipment $piece) => $piece->getQualityBonus()) + (int) Cooker::whereIn('uuid', $uuids)->sum('quality_bonus');
    }

    /**
     * Lists the equipment a meal uses in a stage that adds to its quality, to explain where the quality came from
     * @param Meal $meal The meal, with its cooker if it is cooking
     * @param EquipmentStage $stage The stage
     * @return array<int, array{name: string, bonus: int, multiplier: float}> What each piece adds
     */
    private function describeEquipment(Meal $meal, EquipmentStage $stage): array
    {
        $uuids = $this->boostService->getStageEquipment($meal, $stage);
        $pieces = Equipment::whereIn('uuid', $uuids)->get()
            ->map(fn (Equipment $piece) => ['name' => $piece->name, 'bonus' => $piece->getQualityBonus(), 'multiplier' => $piece->getQualityMultiplier()]);
        $cookers = Cooker::whereIn('uuid', $uuids)->get()
            ->map(fn (Cooker $cooker) => ['name' => $cooker->name, 'bonus' => $cooker->quality_bonus, 'multiplier' => $cooker->quality_multiplier]);

        return $pieces->concat($cookers)->filter(fn (array $piece) => $piece['bonus'] != 0 || $piece['multiplier'] != 0)->values()->all();
    }

    /**
     * Gets the multiplier the equipment a meal uses in a stage has on the quality the meal has when it reaches it. The
     * multipliers add up, and each piece of equipment counts once, whatever the amount
     * @param Meal $meal The meal, with its cooker if it is cooking
     * @param EquipmentStage $stage The stage
     * @return float The share of the quality gained, such as 0.3 for 30% more
     */
    private function getEquipmentMultiplier(Meal $meal, EquipmentStage $stage): float
    {
        $uuids = $this->boostService->getStageEquipment($meal, $stage);
        return Equipment::whereIn('uuid', $uuids)->get()->sum(fn (Equipment $piece) => $piece->getQualityMultiplier()) + (float) Cooker::whereIn('uuid', $uuids)->sum('quality_multiplier');
    }

    /**
     * Gets how many minutes are left until a cooking meal is done
     * @param Restaurant $restaurant The restaurant
     * @param Meal $meal The meal
     * @return int The minutes left, rounded up
     * @throws InvalidArgumentException Thrown when the meal isn't cooking
     */
    public function getMinutesUntilDone(Restaurant $restaurant, Meal $meal): int
    {
        $now = $restaurant->getNow();
        if ($meal->getStatusAt($now) !== Meal::STATUS_COOKING) {
            throw new InvalidArgumentException('Only meals that are still cooking can be skipped');
        }

        return max(0, (int) ceil(($meal->cooking_ends_at->getTimestamp() - $now->getTimestamp()) / 60));
    }

    /**
     * Releases the cooking equipment of meals that have finished cooking, which becomes dirty. Containers stay in use,
     * as they hold the meal until it is gone. As whether a meal is done follows from the clock, this catches up after
     * the clock moved
     * @param Restaurant $restaurant The restaurant
     */
    public function settleFinishedMeals(Restaurant $restaurant): void
    {
        $finished = Meal::where('restaurant_uuid', $restaurant->uuid)
            ->where('status', Meal::STATUS_COOKING)
            ->where('cooking_settled', false)
            ->where('cooking_ends_at', '<=', $restaurant->getNow())
            ->get();

        foreach ($finished as $meal) {
            DB::transaction(function () use ($restaurant, $meal) {
                $this->equipmentService->releaseEquipment($restaurant, $this->equipmentService->filterEquipment($meal, EquipmentStage::COOKING, container: false), dirty: true);

                $meal->cooking_settled = true;
                $meal->save();

                $this->eventService->log($restaurant, ($meal->Recipe?->name ?? 'A meal') . ' finished cooking', Event::SUBJECT_MEAL, $meal->uuid, $meal->cooking_ends_at);
            });
        }
    }

    //| Serving

    /**
     * Takes a done meal out of its cooker to be served, from which moment a hot or cold meal starts losing its
     * temperature
     * @param Restaurant $restaurant The restaurant
     * @param Meal $meal The meal
     * @throws InvalidArgumentException Thrown when the meal isn't done
     */
    public function serveMeal(Restaurant $restaurant, Meal $meal): void
    {
        // Containers used for cooking hold the meal until it is gone, the rest is released once cooking finished
        $this->settleFinishedMeals($restaurant);
        $meal->refresh();

        $now = $restaurant->getNow();
        if ($meal->getStatusAt($now) !== Meal::STATUS_DONE) {
            throw new InvalidArgumentException('Only meals that are done cooking can be served');
        }

        $meal->status = Meal::STATUS_SERVING;
        $meal->cooker_uuid = null;
        $meal->cooker_slot = null;
        // It starts cooling off once a cook has moved it out of the cooker
        $meal->cooled_at = $this->movingService->queue($restaurant, $meal) ? null : $now;
        $meal->save();
    }

    /**
     * Puts a hot or cold meal that was taken out of its cooker back in one, which heats or cools it again. It takes the
     * recipe's heating time, less when the meal still has some of its temperature left, and costs the recipe's reheat
     * penalty in the same way, but gets rid of the quality it lost to cooling off. Its freshness and age keep counting
     * @param Restaurant $restaurant The restaurant
     * @param Meal $meal The meal
     * @param Cooker $cooker The cooker
     * @param int $slot Which piece of the cooker to use, from 1
     * @throws InvalidArgumentException Thrown when the meal isn't waiting to be served, isn't hot or cold, has
     *                                  expired, or the cooker doesn't exist or is full
     */
    public function reheatMeal(Restaurant $restaurant, Meal $meal, Cooker $cooker, int $slot): void
    {
        $recipe = $meal->getRecipe();
        $now = $restaurant->getNow();

        if ($meal->status !== Meal::STATUS_SERVING) {
            throw new InvalidArgumentException('Only meals that are ready to serve can be reheated');
        }

        if ($recipe->temperature === null) {
            throw new InvalidArgumentException($recipe->name . ' is neither hot nor cold');
        }

        if ($meal->isSpoiledAt($now)) {
            throw new InvalidArgumentException($recipe->name . ' has expired and can\'t be reheated');
        }

        $this->checkCooker($cooker, $slot);

        DB::transaction(function () use ($restaurant, $meal, $recipe, $cooker, $slot, $now) {
            $this->checkSlotFree($cooker, $slot);

            // How far it has gone to lukewarm decides how long it takes and what it costs
            $lost = 1 - $meal->getHeat($now);
            $meal->status = Meal::STATUS_COOKING;
            $meal->cooker_uuid = $cooker->uuid;
            $meal->cooker_slot = $slot;
            $meal->cooled_at = null;
            $meal->cooking_progress = 0;
            $meal->reheat_minutes = round($recipe->temperature_time * $lost, 2);
            $meal->reheat_loss = round($meal->reheat_loss + $recipe->reheat_penalty * $lost, 2);
            // Its cooking equipment was released, or never used, so there is nothing to settle once it is done
            $meal->cooking_settled = true;
            $meal->unattended = false;
            if ($this->movingService->queue($restaurant, $meal)) {
                $meal->save();
            } else {
                $this->boostService->reschedule($meal, $now);
            }
        });
    }

    /**
     * Checks that a cooker has the slot asked for
     * @param Cooker $cooker The cooker
     * @param int $slot Which piece of the cooker, from 1
     * @throws InvalidArgumentException Thrown when it has no such slot
     */
    private function checkCooker(Cooker $cooker, int $slot): void
    {
        if ($slot < 1 || $slot > $cooker->amount) {
            throw new InvalidArgumentException('There is no ' . $cooker->name . ' ' . $slot);
        }
    }

    /**
     * Checks that a recipe can be cooked in a cooker, as it is or as made to act as another type by a modifier. A
     * recipe without a cooker type can be cooked in any
     * @param Recipe $recipe The recipe
     * @param Cooker $cooker The cooker
     * @param Equipment|null $modifier The cooker modifier used on the cooker, if any
     * @throws InvalidArgumentException Thrown when the modifier doesn't fit the cooker, or the recipe needs another type
     */
    private function checkCookerType(Recipe $recipe, Cooker $cooker, ?Equipment $modifier): void
    {
        $type = $cooker->type;
        if ($modifier !== null) {
            if ($modifier->category !== EquipmentCategory::COOKER_MODIFIER || $modifier->modifier_from !== $cooker->type) {
                throw new InvalidArgumentException($modifier->name . ' can\'t be used on ' . $cooker->name);
            }

            $type = $modifier->modifier_to;
        }

        if ($recipe->cooker_type !== null && $recipe->cooker_type !== $type) {
            throw new InvalidArgumentException($recipe->name . ' needs ' . strtolower($recipe->cooker_type->label()) . ', which ' . $cooker->name . ' isn\'t');
        }
    }

    /**
     * Checks that nothing is cooking in a slot of a cooker, holding the slot until the transaction ends
     * @param Cooker $cooker The cooker
     * @param int $slot Which piece of the cooker, from 1
     * @throws InvalidArgumentException Thrown when it is in use
     */
    private function checkSlotFree(Cooker $cooker, int $slot): void
    {
        $full = Meal::where('cooker_uuid', $cooker->uuid)
            ->where('cooker_slot', $slot)
            ->where('status', Meal::STATUS_COOKING)
            ->lockForUpdate()
            ->exists();

        if ($full) {
            throw new InvalidArgumentException('That ' . $cooker->name . ' is already in use');
        }
    }
    /**
     * Sets how well a finished meal turned out
     * @param Restaurant $restaurant The restaurant
     * @param Meal $meal The meal
     * @param int $quality The quality
     * @throws InvalidArgumentException Thrown when the meal isn't finished yet
     */
    public function setQuality(Restaurant $restaurant, Meal $meal, int $quality): void
    {
        if (!$meal->isFinishedAt($restaurant->getNow())) {
            throw new InvalidArgumentException('Only finished meals have a quality');
        }

        $meal->quality = $quality;
        $meal->save();
    }

    //| Plating

    /**
     * Sets a portion of a cooked meal aside to be plated, putting the recipe's tableware in use. The portion keeps the
     * meal's quality, with the bonus quality and multiplier of the serving equipment added, and ages as the meal does.
     * It is plated once the plating time of its recipe has been worked, which adds the plating skill of whoever plates
     * it, and needs the recipe's serving tools. A portion taken from a cooker starts cooling off as it is set aside.
     * Setting aside the last portion finishes the meal, which makes its containers dirty
     * @param Restaurant $restaurant The restaurant
     * @param Meal $meal The meal
     * @return ServedMeal The plated portion
     * @throws InvalidArgumentException Thrown when the meal isn't cooked, is substandard or has expired, or too little
     *                                  serving equipment is clean
     */
    public function plateMeal(Restaurant $restaurant, Meal $meal): ServedMeal
    {
        $this->settleFinishedMeals($restaurant);
        $meal->refresh();

        $now = $restaurant->getNow();
        $status = $meal->getStatusAt($now);
        if ($status !== Meal::STATUS_DONE && $status !== Meal::STATUS_SERVING) {
            throw new InvalidArgumentException('Only cooked meals can be plated');
        }

        if ($meal->isSpoiledAt($now)) {
            throw new InvalidArgumentException($meal->Recipe->name . ' has expired and can\'t be served');
        }

        if ($meal->isSubstandard()) {
            throw new InvalidArgumentException($meal->Recipe->name . ' is substandard and can\'t be served');
        }

        return DB::transaction(function () use ($restaurant, $meal, $now) {
            [$tools, $tableware] = $this->equipmentService->splitServing($meal);
            $this->equipmentService->useEquipment($restaurant, $tableware, EquipmentStage::SERVING);

            // The serving equipment's multiplier works on the quality the meal is served at
            $serving = $this->getEquipmentBonus($meal, EquipmentStage::SERVING);
            $multiplier = round(($meal->getServedQuality() ?? 0) * $this->getEquipmentMultiplier($meal, EquipmentStage::SERVING), 2);
            $plate = new ServedMeal();
            $plate->restaurant_uuid = $restaurant->uuid;
            $plate->recipe_uuid = $meal->recipe_uuid;
            $plate->quality = $meal->quality !== null ? round($meal->getServedQuality() + $multiplier + $serving, 2) : null;
            // Kept with the portion, as the meal it came from is gone once its last portion is plated
            $plate->quality_stages = $meal->getQualityStages() + ['serving_multiplier' => $multiplier, 'serving_equipment' => (float) $serving];
            $plate->finished_at = $meal->finished_at;
            $plate->cooled_at = $meal->cooled_at ?? $now;
            $plate->fresh_for_bonus = $meal->fresh_for_bonus;
            $plate->expires_at = $meal->expires_at;
            $plate->equipment = array_map(fn (array $entry) => ['equipment_uuid' => $entry['equipment_uuid'], 'amount' => $entry['amount']], $tableware);
            $plate->tools = array_map(fn (array $entry) => ['equipment_uuid' => $entry['equipment_uuid'], 'amount' => $entry['amount']], $tools);
            $plating = $meal->getRecipe()->plating_speed;
            $plate->plated_at = $plating > 0 ? null : $now;
            $plate->save();
            if ($plating > 0) {
                $this->platingService->queue($restaurant, $plate, $plating);
            }

            $meal->portions_left = max(0, $meal->portions_left - 1);
            if ($meal->portions_left === 0) {
                $this->finishMeal($restaurant, $meal);
            } else {
                $meal->save();
            }

            return $plate;
        });
    }

    /**
     * Throws away a plated portion that hasn't been brought to a table, making its serving equipment dirty
     * @param Restaurant $restaurant The restaurant
     * @param ServedMeal $plate The plated portion
     * @throws InvalidArgumentException Thrown when it has already been brought to a table
     */
    public function scrapPlate(Restaurant $restaurant, ServedMeal $plate): void
    {
        if ($plate->order_item_uuid !== null) {
            throw new InvalidArgumentException('This plate has already been served');
        }

        DB::transaction(function () use ($restaurant, $plate) {
            $this->equipmentService->releaseEquipment($restaurant, $plate->equipment ?? [], dirty: true);
            Work::where('served_meal_uuid', $plate->uuid)->where('station', WorkStation::PLATING->value)->delete();
            $plate->delete();
        });
    }

    /**
     * Finishes a meal whose last portion is gone, so whatever still held it can be washed
     * @param Restaurant $restaurant The restaurant
     * @param Meal $meal The meal
     */
    private function finishMeal(Restaurant $restaurant, Meal $meal): void
    {
        $this->equipmentService->releaseEquipment($restaurant, $this->equipmentService->getEquipmentInUse($meal), dirty: true);
        $meal->delete();
    }

    //| Meals in meals

    /**
     * Puts a finished meal into a meal being prepared whose recipe takes it, covering all the portions still missing
     * for that requirement. Any portions of the finished meal left over are plated. Equipment the finished meal still
     * holds that the receiving meal uses as well stays in use for it, rather than being washed
     * @param Restaurant $restaurant The restaurant
     * @param Meal $meal The meal being prepared
     * @param Meal $source The finished meal to put in
     * @param bool $plateRemaining Whether leftover portions of the finished meal may be plated
     * @throws InvalidArgumentException Thrown when the meal isn't being prepared or doesn't take the finished meal, the
     *                                  finished meal isn't finished, has spoiled or has too few portions, or leftover
     *                                  portions weren't allowed to be plated
     */
    public function supplyMeal(Restaurant $restaurant, Meal $meal, Meal $source, bool $plateRemaining = false): void
    {
        $this->settleFinishedMeals($restaurant);
        $meal->refresh();
        $source->refresh();
        $now = $restaurant->getNow();

        if ($meal->uuid === $source->uuid) {
            throw new InvalidArgumentException('A meal can\'t be put into itself');
        }

        if ($meal->status !== Meal::STATUS_PLANNED && $meal->status !== Meal::STATUS_PREPPED) {
            throw new InvalidArgumentException('Meals can only be put into meals being prepared');
        }

        if (!$source->isFinishedAt($now)) {
            throw new InvalidArgumentException('Only finished meals can be put into another meal');
        }

        if ($source->isSpoiledAt($now)) {
            throw new InvalidArgumentException('Spoiled meals can\'t be put into another meal');
        }

        $sourceRecipe = $source->getRecipe();
        $requirement = collect($this->getMissingMeals($meal))->first(fn (array $missing) => $missing['requirement']->accepts($sourceRecipe));
        if ($requirement === null) {
            throw new InvalidArgumentException(sprintf('%s doesn\'t need %s', $meal->getRecipe()->name, $sourceRecipe->name));
        }

        $needed = $requirement['portions'];
        if ($source->portions_left < $needed) {
            throw new InvalidArgumentException(sprintf('Not enough %s: %d portions needed, %d left', $sourceRecipe->name, $needed, $source->portions_left));
        }

        $remaining = $source->portions_left - $needed;
        if ($remaining > 0 && !$plateRemaining) {
            throw new InvalidArgumentException(sprintf('The %d portions of %s left over need to be plated', $remaining, $sourceRecipe->name));
        }

        DB::transaction(function () use ($restaurant, $meal, $source, $requirement, $needed, $remaining, $now) {
            $this->equipmentService->carryEquipment($restaurant, $source, $meal);

            $supplied = $meal->supplied ?? [];
            $supplied[$requirement['requirement']->uuid] = ($supplied[$requirement['requirement']->uuid] ?? 0) + $needed;
            $meal->supplied = $supplied;
            $meal->save();

            $source->portions_left = $remaining;
            $source->save();

            if ($remaining > 0) {
                // Plating the last portion finishes the meal, washing what still held it
                for ($portion = 0; $portion < $remaining; $portion++) {
                    $this->plateMeal($restaurant, $source);
                }
            } else {
                $this->finishMeal($restaurant, $source);
            }

            $this->skipCookingIfReady($restaurant, $meal, $now);
        });
    }

    /**
     * Gets the other meals a meal still waits on to be put in, per requirement of its recipe
     * @param Meal $meal The meal
     * @return array The missing meals, each with the requirement, its label and how many portions are still missing
     */
    public function getMissingMeals(Meal $meal): array
    {
        $supplied = $meal->supplied ?? [];
        $missing = [];

        // Specific recipes are matched before categories, so a meal fulfils the most fitting requirement
        $requirements = $meal->Recipe->RecipeMeals->sortBy(fn (RecipeMeal $requirement) => $requirement->required_recipe_uuid === null);
        foreach ($requirements as $requirement) {
            $portions = $requirement->portions - ($supplied[$requirement->uuid] ?? 0);
            if ($portions > 0) {
                $missing[] = ['requirement' => $requirement, 'name' => $requirement->getLabel(), 'portions' => $portions];
            }
        }

        return $missing;
    }
}
