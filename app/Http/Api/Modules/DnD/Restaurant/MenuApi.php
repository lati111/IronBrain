<?php
namespace App\Http\Api\Modules\DnD\Restaurant;

use App\Http\Api\AbstractApi;
use App\Http\Api\Modules\DnD\Restaurant\Traits\ResolvesRestaurant;
use App\Http\Api\Modules\DnD\Restaurant\Traits\RespondsWithErrors;
use App\Models\DnD\Restaurant\MenuPreset;
use App\Models\DnD\Restaurant\Restaurant;
use App\Service\DnD\Restaurant\InventoryStateService;
use App\Service\DnD\Restaurant\MenuService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The restaurant's menu: which recipes are on it, and the presets it is saved to and loaded from
 */
class MenuApi extends AbstractApi
{
    use RespondsWithErrors, ResolvesRestaurant;

    public function __construct(
        private readonly MenuService $menuService,
        private readonly InventoryStateService $inventoryStateService,
    ) {
    }

    /**
     * Puts recipes on the menu or takes them off it
     * @param Request $request The request parameters as given by Laravel
     * @param string $restaurant_uuid The uuid of the restaurant
     * @return JsonResponse The updated inventory state in JSON format
     */
    public function setRecipes(Request $request, string $restaurant_uuid): JsonResponse
    {
        $invalid = $this->validateRequest($request, [
            'recipes'   => 'required|array|min:1|max:500',
            'recipes.*' => 'string|max:255',
            'on_menu'   => 'required|boolean',
        ]);
        if ($invalid !== null) return $invalid;

        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) return $this->notFound('Restaurant');

        $onMenu = $request->boolean('on_menu');
        $this->menuService->setOnMenu($restaurant, $request->get('recipes'), $onMenu);

        return $this->respondWithMenu($restaurant, $onMenu ? 'Put on the menu' : 'Taken off the menu');
    }

    /**
     * Saves the menu as it is now as a new preset
     * @param Request $request The request parameters as given by Laravel
     * @param string $restaurant_uuid The uuid of the restaurant
     * @return JsonResponse The uuid of the preset and the updated inventory state in JSON format
     */
    public function createPreset(Request $request, string $restaurant_uuid): JsonResponse
    {
        $invalid = $this->validateRequest($request, ['name' => 'required|string|max:64']);
        if ($invalid !== null) return $invalid;

        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) return $this->notFound('Restaurant');

        $preset = $this->menuService->savePreset($restaurant, trim($request->get('name')));

        return $this->respondWithMenu($restaurant, 'Menu saved', Response::HTTP_CREATED, ['uuid' => $preset->uuid]);
    }

    /**
     * Replaces a preset with the menu as it is now
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $preset_uuid The uuid of the preset
     * @return JsonResponse The updated inventory state in JSON format
     */
    public function updatePreset(string $restaurant_uuid, string $preset_uuid): JsonResponse
    {
        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) return $this->notFound('Restaurant');

        $preset = $this->findInRestaurant(MenuPreset::class, $restaurant, $preset_uuid);
        if ($preset === null) return $this->notFound('Menu preset');

        $this->menuService->updatePreset($preset);

        return $this->respondWithMenu($restaurant, 'Menu preset updated');
    }

    /**
     * Puts exactly the recipes of a preset on the menu
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $preset_uuid The uuid of the preset
     * @return JsonResponse The updated inventory state in JSON format
     */
    public function loadPreset(string $restaurant_uuid, string $preset_uuid): JsonResponse
    {
        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) return $this->notFound('Restaurant');

        $preset = $this->findInRestaurant(MenuPreset::class, $restaurant, $preset_uuid);
        if ($preset === null) return $this->notFound('Menu preset');

        $this->menuService->loadPreset($restaurant, $preset);

        return $this->respondWithMenu($restaurant, 'Menu loaded');
    }

    /**
     * Responds with the updated inventory state, which holds the menu
     * @param Restaurant $restaurant The restaurant
     * @param string $message The message
     * @param int $status The status code
     * @param array $data Anything to respond with ahead of the inventory state
     * @return JsonResponse The data and the inventory state in JSON format
     */
    private function respondWithMenu(Restaurant $restaurant, string $message, int $status = Response::HTTP_OK, array $data = []): JsonResponse
    {
        return $this->respond($status, $message, $data + ['inventory' => $this->inventoryStateService->getInventory($restaurant)]);
    }
}
