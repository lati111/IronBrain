<?php
namespace App\Http\Api\Modules\DnD\Restaurant;

use App\Enum\DnD\Restaurant\CookerType;
use App\Enum\DnD\Restaurant\EquipmentCategory;
use App\Http\Api\Modules\DnD\Restaurant\Traits\ResolvesRestaurant;
use App\Models\DnD\Restaurant\Cooker;
use App\Models\DnD\Restaurant\Equipment;
use App\Models\DnD\Restaurant\Ingredient;
use App\Models\DnD\Restaurant\Recipe;
use App\Models\DnD\Restaurant\Restaurant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage as FileStorage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * The ingredient and equipment types the items in the restaurant's inventory are of
 */
class ItemTypeApi extends AbstractInventoryApi
{
    use ResolvesRestaurant;

    /** @var string The message for a cooker modifier that doesn't say which types it goes between */
    private const string STATS_MISSING = 'Equipment that is not a variant needs a size and a cleaning time';
    private const string MODIFIER_INCOMPLETE = 'A cooker modifier needs the type of cooker it goes on and the type it makes it';

    /** @var string The folder ingredient icons are saved in */
    private const string INGREDIENT_ICON_PATH = 'modules/dnd/restaurant/ingredient';

    //| Ingredients

    /**
     * Creates a new ingredient type for the restaurant
     * @param Request $request The request parameters as given by Laravel
     * @param string $restaurant_uuid The uuid of the restaurant
     * @return JsonResponse The uuid of the ingredient and the updated inventory state in JSON format
     */
    public function createIngredient(Request $request, string $restaurant_uuid): JsonResponse
    {
        $invalid = $this->validateRequest($request, [
            'name'       => 'required|string|max:64',
            'category'   => 'nullable|string|max:64',
            'tags'       => 'nullable|string|max:255',
            'expires_in' => 'required|integer|min:0',
            'size'       => 'required|numeric|gt:0|max:999999',
            'quality'    => 'nullable|integer|min:-9999|max:9999',
            'difficulty' => 'nullable|integer|min:-9999|max:9999',
            'parent_uuid' => 'nullable|string|max:255',
            'icon'       => 'nullable|image|max:2048',
        ]);
        if ($invalid !== null) {
            return $invalid;
        }

        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->notFound('Restaurant');
        }

        $parentUuid = $request->get('parent_uuid');
        if ($this->isMissingParent(Ingredient::class, $restaurant, $parentUuid)) {
            return $this->notFound('Parent ingredient');
        }

        $ingredient = new Ingredient();
        $ingredient->restaurant_uuid = $restaurant->uuid;
        $ingredient->parent_uuid     = $parentUuid;
        $ingredient->name            = $request->get('name');
        $ingredient->category        = $this->normalizeCategory($request->get('category'));
        $ingredient->tags            = $this->normalizeTags($request->get('tags'));
        $ingredient->expires_in      = (int) $request->get('expires_in');
        $ingredient->size            = round((float) $request->get('size'), 2);
        $ingredient->quality         = (int) $request->get('quality', 0);
        $ingredient->difficulty      = (int) $request->get('difficulty', 0);

        if ($request->hasFile('icon')) {
            $ingredient->icon = FileStorage::putFile(self::INGREDIENT_ICON_PATH, $request->file('icon'));
        }

        $ingredient->save();

        return $this->respondWithInventory(Response::HTTP_CREATED, 'Ingredient created', $restaurant, ['uuid' => $ingredient->uuid]);
    }

    /**
     * Updates an existing ingredient type for the restaurant. Any field that is left out keeps its current value
     * @param Request $request The request parameters as given by Laravel
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $ingredient_uuid The uuid of the ingredient
     * @return JsonResponse The updated inventory state in JSON format
     */
    public function editIngredient(Request $request, string $restaurant_uuid, string $ingredient_uuid): JsonResponse
    {
        $invalid = $this->validateRequest($request, [
            'name'       => 'nullable|string|max:64',
            'category'   => 'nullable|string|max:64',
            'tags'       => 'nullable|string|max:255',
            'expires_in' => 'nullable|integer|min:0',
            'size'       => 'nullable|numeric|gt:0|max:999999',
            'quality'    => 'nullable|integer|min:-9999|max:9999',
            'difficulty' => 'nullable|integer|min:-9999|max:9999',
            'parent_uuid' => 'nullable|string|max:255',
            'icon'       => 'nullable|image|max:2048',
        ]);
        if ($invalid !== null) {
            return $invalid;
        }

        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->notFound('Restaurant');
        }

        $ingredient = $this->findInRestaurant(Ingredient::class, $restaurant, $ingredient_uuid);
        if ($ingredient === null) {
            return $this->notFound('Ingredient');
        }

        $ingredient->name       = $request->get('name', $ingredient->name);
        $ingredient->category   = $request->has('category') ? $this->normalizeCategory($request->get('category')) : $ingredient->category;
        $ingredient->tags       = $request->has('tags') ? $this->normalizeTags($request->get('tags')) : $ingredient->tags;
        $ingredient->expires_in = $request->has('expires_in') ? (int) $request->get('expires_in') : $ingredient->expires_in;
        $ingredient->size       = $request->has('size') ? round((float) $request->get('size'), 2) : $ingredient->size;
        $ingredient->quality    = $request->filled('quality') ? (int) $request->get('quality') : $ingredient->quality;
        $ingredient->difficulty = $request->filled('difficulty') ? (int) $request->get('difficulty') : $ingredient->difficulty;

        if ($request->has('parent_uuid')) {
            $parentUuid = $request->get('parent_uuid');
            if ($parentUuid === $ingredient->uuid) {
                return $this->respond(Response::HTTP_BAD_REQUEST, 'An ingredient cannot be a variant of itself');
            }
            if ($this->isMissingParent(Ingredient::class, $restaurant, $parentUuid)) {
                return $this->notFound('Parent ingredient');
            }
            $ingredient->parent_uuid = $parentUuid;
        }

        if ($request->hasFile('icon')) {
            $oldIcon = $ingredient->icon;
            $ingredient->icon = FileStorage::putFile(self::INGREDIENT_ICON_PATH, $request->file('icon'));
            if ($oldIcon !== null) {
                FileStorage::delete($oldIcon);
            }
        }

        $ingredient->save();

        return $this->respondWithInventory(Response::HTTP_OK, 'Ingredient updated', $restaurant, ['uuid' => $ingredient->uuid]);
    }

    /**
     * Deletes an ingredient type. It is removed from every storage space and recipe it was part of
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $ingredient_uuid The uuid of the ingredient
     * @return JsonResponse The updated inventory state in JSON format
     */
    public function deleteIngredient(string $restaurant_uuid, string $ingredient_uuid): JsonResponse
    {
        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->notFound('Restaurant');
        }

        $ingredient = $this->findInRestaurant(Ingredient::class, $restaurant, $ingredient_uuid);
        if ($ingredient === null) {
            return $this->notFound('Ingredient');
        }

        $icon = $ingredient->icon;
        $ingredient->delete();
        if ($icon !== null) {
            FileStorage::delete($icon);
        }

        return $this->respondWithInventory(Response::HTTP_OK, 'Ingredient deleted', $restaurant);
    }

    //| Equipment

    /**
     * Creates a new equipment type for the restaurant
     * @param Request $request The request parameters as given by Laravel
     * @param string $restaurant_uuid The uuid of the restaurant
     * @return JsonResponse The uuid of the equipment and the updated inventory state in JSON format
     */
    public function createEquipment(Request $request, string $restaurant_uuid): JsonResponse
    {
        $invalid = $this->validateRequest($request, [
            'name'             => 'required|string|max:64',
            'description'      => 'nullable|string',
            'category'         => ['required', 'string', Rule::in(EquipmentCategory::values())],
            'modifier_from'    => ['nullable', 'string', Rule::in(CookerType::values())],
            'modifier_to'      => ['nullable', 'string', Rule::in(CookerType::values())],
            'conversion_rate'  => 'nullable|numeric|min:1|max:100',
            'cleaning_time'    => 'nullable|numeric|min:0|max:999999',
            'quality_bonus'    => 'nullable|integer|min:-9999|max:9999',
            'quality_multiplier' => 'nullable|numeric|min:-1|max:999',
            'size'             => 'nullable|numeric|gt:0|max:999999',
            'parent_uuid'      => 'nullable|string|max:255',
            'requires_storage' => 'nullable|boolean',
        ]);
        if ($invalid !== null) {
            return $invalid;
        }

        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->notFound('Restaurant');
        }

        $parentUuid = $request->get('parent_uuid');
        if ($this->isMissingParent(Equipment::class, $restaurant, $parentUuid)) {
            return $this->notFound('Parent equipment');
        }

        $equipment = new Equipment();
        $equipment->restaurant_uuid  = $restaurant->uuid;
        $equipment->parent_uuid      = $parentUuid;
        $equipment->name             = $request->get('name');
        $equipment->description      = $request->get('description');
        $equipment->category         = EquipmentCategory::from($request->get('category'));
        // Equipment needs storage unless explicitly said otherwise
        $equipment->requires_storage = $request->has('requires_storage') ? $request->boolean('requires_storage') : true;
        if (!$this->setStats($equipment, $request)) {
            return $this->respond(Response::HTTP_BAD_REQUEST, self::STATS_MISSING);
        }
        if (!$this->setModifier($equipment, $request)) {
            return $this->respond(Response::HTTP_BAD_REQUEST, self::MODIFIER_INCOMPLETE);
        }
        $equipment->save();

        return $this->respondWithInventory(Response::HTTP_CREATED, 'Equipment created', $restaurant, ['uuid' => $equipment->uuid]);
    }

    /**
     * Updates an existing equipment type for the restaurant. Any field that is left out keeps its current value
     * @param Request $request The request parameters as given by Laravel
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $equipment_uuid The uuid of the equipment
     * @return JsonResponse The updated inventory state in JSON format
     */
    public function editEquipment(Request $request, string $restaurant_uuid, string $equipment_uuid): JsonResponse
    {
        $invalid = $this->validateRequest($request, [
            'name'             => 'nullable|string|max:64',
            'description'      => 'nullable|string',
            'category'         => ['nullable', 'string', Rule::in(EquipmentCategory::values())],
            'modifier_from'    => ['nullable', 'string', Rule::in(CookerType::values())],
            'modifier_to'      => ['nullable', 'string', Rule::in(CookerType::values())],
            'conversion_rate'  => 'nullable|numeric|min:1|max:100',
            'cleaning_time'    => 'nullable|numeric|min:0|max:999999',
            'quality_bonus'    => 'nullable|integer|min:-9999|max:9999',
            'quality_multiplier' => 'nullable|numeric|min:-1|max:999',
            'size'             => 'nullable|numeric|gt:0|max:999999',
            'parent_uuid'      => 'nullable|string|max:255',
            'requires_storage' => 'nullable|boolean',
        ]);
        if ($invalid !== null) {
            return $invalid;
        }

        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->notFound('Restaurant');
        }

        $equipment = $this->findInRestaurant(Equipment::class, $restaurant, $equipment_uuid);
        if ($equipment === null) {
            return $this->notFound('Equipment');
        }

        if ($request->has('parent_uuid')) {
            $parentUuid = $request->get('parent_uuid');
            if ($parentUuid === $equipment->uuid) {
                return $this->respond(Response::HTTP_BAD_REQUEST, 'Equipment cannot be its own parent');
            }
            if ($this->isMissingParent(Equipment::class, $restaurant, $parentUuid)) {
                return $this->notFound('Parent equipment');
            }
            $equipment->parent_uuid = $parentUuid;
        }

        if ($request->has('requires_storage')) {
            $requiresStorage = $request->boolean('requires_storage');
            if ($requiresStorage !== $equipment->requires_storage && $this->inventoryService->getTotalStock($equipment) > 0) {
                return $this->respond(Response::HTTP_BAD_REQUEST, 'Remove all stored and owned ' . $equipment->name . ' before changing its storage requirement');
            }
            $equipment->requires_storage = $requiresStorage;
        }

        $equipment->name          = $request->get('name', $equipment->name);
        $equipment->description   = $request->has('description') ? $request->get('description') : $equipment->description;
        $equipment->category      = $request->filled('category') ? EquipmentCategory::from($request->get('category')) : $equipment->category;
        if (!$this->setStats($equipment, $request)) {
            return $this->respond(Response::HTTP_BAD_REQUEST, self::STATS_MISSING);
        }
        if (!$this->setModifier($equipment, $request)) {
            return $this->respond(Response::HTTP_BAD_REQUEST, self::MODIFIER_INCOMPLETE);
        }
        $equipment->save();

        return $this->respondWithInventory(Response::HTTP_OK, 'Equipment updated', $restaurant, ['uuid' => $equipment->uuid]);
    }

    /**
     * Deletes an equipment type. It is removed from every storage space and recipe it was part of, and any
     * equipment that was part of it no longer has a parent
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $equipment_uuid The uuid of the equipment
     * @return JsonResponse The updated inventory state in JSON format
     */
    public function deleteEquipment(string $restaurant_uuid, string $equipment_uuid): JsonResponse
    {
        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->notFound('Restaurant');
        }

        $equipment = $this->findInRestaurant(Equipment::class, $restaurant, $equipment_uuid);
        if ($equipment === null) {
            return $this->notFound('Equipment');
        }

        $equipment->delete();

        return $this->respondWithInventory(Response::HTTP_OK, 'Equipment deleted', $restaurant);
    }

    //| Cookers

    /**
     * Creates a new cooker for the restaurant
     * @param Request $request The request parameters as given by Laravel
     * @param string $restaurant_uuid The uuid of the restaurant
     * @return JsonResponse The uuid of the cooker and the updated inventory state in JSON format
     */
    public function createCooker(Request $request, string $restaurant_uuid): JsonResponse
    {
        $invalid = $this->validateRequest($request, [
            'name'               => 'required|string|max:64',
            'description'        => 'nullable|string',
            'type'               => ['required', 'string', Rule::in(CookerType::values())],
            'multiplier'         => 'required|numeric|min:0',
            'quality_bonus'      => 'nullable|integer|min:-9999|max:9999',
            'quality_multiplier' => 'nullable|numeric|min:-1|max:999',
            'amount'             => 'nullable|integer|min:0|max:9999',
        ]);
        if ($invalid !== null) {
            return $invalid;
        }

        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->notFound('Restaurant');
        }

        $cooker = new Cooker();
        $cooker->restaurant_uuid    = $restaurant->uuid;
        $cooker->name               = $request->get('name');
        $cooker->description        = $request->get('description');
        $cooker->type               = CookerType::from($request->get('type'));
        $cooker->multiplier         = (float) $request->get('multiplier');
        $cooker->quality_bonus      = (int) $request->get('quality_bonus', 0);
        $cooker->quality_multiplier = round((float) $request->get('quality_multiplier', 1), 2);
        $cooker->amount             = (int) $request->get('amount', 0);
        $cooker->save();

        return $this->respondWithInventory(Response::HTTP_CREATED, 'Cooker created', $restaurant, ['uuid' => $cooker->uuid]);
    }

    /**
     * Updates an existing cooker of the restaurant. Any field that is left out keeps its current value
     * @param Request $request The request parameters as given by Laravel
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $cooker_uuid The uuid of the cooker
     * @return JsonResponse The updated inventory state in JSON format
     */
    public function editCooker(Request $request, string $restaurant_uuid, string $cooker_uuid): JsonResponse
    {
        $invalid = $this->validateRequest($request, [
            'name'               => 'nullable|string|max:64',
            'description'        => 'nullable|string',
            'type'               => ['nullable', 'string', Rule::in(CookerType::values())],
            'multiplier'         => 'nullable|numeric|min:0',
            'quality_bonus'      => 'nullable|integer|min:-9999|max:9999',
            'quality_multiplier' => 'nullable|numeric|min:-1|max:999',
            'amount'             => 'nullable|integer|min:0|max:9999',
        ]);
        if ($invalid !== null) {
            return $invalid;
        }

        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->notFound('Restaurant');
        }

        $cooker = $this->findInRestaurant(Cooker::class, $restaurant, $cooker_uuid);
        if ($cooker === null) {
            return $this->notFound('Cooker');
        }

        $cooker->name               = $request->get('name', $cooker->name);
        $cooker->description        = $request->has('description') ? $request->get('description') : $cooker->description;
        $cooker->type               = $request->filled('type') ? CookerType::from($request->get('type')) : $cooker->type;
        $cooker->multiplier         = $request->has('multiplier') ? (float) $request->get('multiplier') : $cooker->multiplier;
        $cooker->quality_bonus      = $request->filled('quality_bonus') ? (int) $request->get('quality_bonus') : $cooker->quality_bonus;
        $cooker->quality_multiplier = $request->filled('quality_multiplier') ? round((float) $request->get('quality_multiplier'), 2) : $cooker->quality_multiplier;
        $cooker->amount             = $request->has('amount') ? (int) $request->get('amount') : $cooker->amount;
        $cooker->save();

        return $this->respondWithInventory(Response::HTTP_OK, 'Cooker updated', $restaurant, ['uuid' => $cooker->uuid]);
    }

    /**
     * Deletes a cooker, along with the meals cooking in it
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $cooker_uuid The uuid of the cooker
     * @return JsonResponse The updated inventory state in JSON format
     */
    public function deleteCooker(string $restaurant_uuid, string $cooker_uuid): JsonResponse
    {
        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->notFound('Restaurant');
        }

        $cooker = $this->findInRestaurant(Cooker::class, $restaurant, $cooker_uuid);
        if ($cooker === null) {
            return $this->notFound('Cooker');
        }

        $cooker->delete();

        return $this->respondWithInventory(Response::HTTP_OK, 'Cooker deleted', $restaurant);
    }

    //| Helpers

    /**
     * Sets the stats of equipment from the request. A stat that is sent empty is left empty, which makes a variant take
     * it from its parent. Equipment that is not a variant has to give its size and cleaning time, and has no quality
     * bonus or multiplier unless it gives one
     * @param Equipment $equipment The equipment, with its parent already set
     * @param Request $request The request parameters as given by Laravel
     * @return bool Whether the equipment is a variant, or has its size and cleaning time
     */
    private function setStats(Equipment $equipment, Request $request): bool
    {
        $stats = [
            'size'               => fn(float $value) => round($value, 2),
            'cleaning_time'      => fn(float $value) => round($value, 2),
            'quality_bonus'      => fn(float $value) => (int) $value,
            'quality_multiplier' => fn(float $value) => round($value, 2),
        ];
        foreach ($stats as $stat => $cast) {
            if (!$request->has($stat)) continue;
            $equipment->$stat = $request->filled($stat) ? $cast((float) $request->get($stat)) : null;
        }

        if ($equipment->parent_uuid !== null) return true;

        $equipment->quality_bonus ??= 0;
        $equipment->quality_multiplier ??= 0;
        return $equipment->size !== null && $equipment->cleaning_time !== null;
    }

    /**
     * Sets the types a cooker modifier goes between and its conversion rate from the request, and clears them for other
     * equipment. A modifier that is not a variant converts nothing but the cooker unless it gives a rate
     * @param Equipment $equipment The equipment, with its category already set
     * @param Request $request The request parameters as given by Laravel
     * @return bool Whether the equipment is not a cooker modifier, or has both types
     */
    private function setModifier(Equipment $equipment, Request $request): bool
    {
        if ($equipment->category !== EquipmentCategory::COOKER_MODIFIER) {
            $equipment->modifier_from = $equipment->modifier_to = $equipment->conversion_rate = null;
            return true;
        }

        if ($request->has('conversion_rate')) {
            $equipment->conversion_rate = $request->filled('conversion_rate') ? round((float) $request->get('conversion_rate'), 2) : null;
        }
        if ($equipment->parent_uuid === null) {
            $equipment->conversion_rate ??= 100;
        }

        $equipment->modifier_from = $request->filled('modifier_from') ? CookerType::from($request->get('modifier_from')) : $equipment->modifier_from;
        $equipment->modifier_to   = $request->filled('modifier_to') ? CookerType::from($request->get('modifier_to')) : $equipment->modifier_to;

        return $equipment->modifier_from !== null && $equipment->modifier_to !== null;
    }

    /**
     * Checks whether a parent was given that the restaurant doesn't have, for a type that is a variant of another
     * @param string $model The model of the type, Ingredient or Equipment
     * @param Restaurant $restaurant The restaurant
     * @param string|null $parentUuid The uuid of the parent, or null for none
     * @return bool Whether the parent was given but not found
     */
    private function isMissingParent(string $model, Restaurant $restaurant, ?string $parentUuid): bool
    {
        return $parentUuid !== null && $this->findInRestaurant($model, $restaurant, $parentUuid) === null;
    }

    /**
     * Tidies up a category as entered, where an empty one means no category
     * @param string|null $category The category as entered
     * @return string|null The category, or null for none
     */
    private function normalizeCategory(?string $category): ?string
    {
        $category = trim($category ?? '');
        return $category === '' ? null : $category;
    }

    /**
     * Tidies up comma separated tags as entered, where no tags means none
     * @param string|null $tags The tags as entered
     * @return string|null The tags, lowercase and comma separated, or null for none
     */
    private function normalizeTags(?string $tags): ?string
    {
        $tags = implode(',', Recipe::splitTags($tags));
        return $tags === '' ? null : $tags;
    }
}
