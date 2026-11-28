<?php

namespace App\Service\DnD\Restaurant;

use App\Models\DnD\Restaurant\MenuPreset;
use App\Models\DnD\Restaurant\Recipe;
use App\Models\DnD\Restaurant\Restaurant;

class MenuService
{
    /**
     * Puts recipes on the menu or takes them off it
     * @param Restaurant $restaurant The restaurant
     * @param string[] $recipes The uuids of the recipes, of which those that aren't the restaurant's are ignored
     * @param bool $onMenu Whether they are put on the menu
     */
    public function setOnMenu(Restaurant $restaurant, array $recipes, bool $onMenu): void
    {
        Recipe::where('restaurant_uuid', $restaurant->uuid)->whereIn('uuid', $recipes)->update(['on_menu' => $onMenu]);
    }

    /**
     * Saves the menu as it is now as a preset
     * @param Restaurant $restaurant The restaurant
     * @param string $name The name of the preset
     * @return MenuPreset The preset
     */
    public function savePreset(Restaurant $restaurant, string $name): MenuPreset
    {
        $preset = new MenuPreset();
        $preset->restaurant_uuid = $restaurant->uuid;
        $preset->name = $name;
        $preset->recipes = $this->getMenu($restaurant);
        $preset->save();

        return $preset;
    }

    /**
     * Replaces what a preset holds with the menu as it is now
     * @param MenuPreset $preset The preset
     */
    public function updatePreset(MenuPreset $preset): void
    {
        $preset->recipes = $this->getMenu($preset->getRestaurant());
        $preset->save();
    }

    /**
     * Puts exactly the recipes of a preset on the menu, so every other recipe is taken off it
     * @param Restaurant $restaurant The restaurant
     * @param MenuPreset $preset The preset
     */
    public function loadPreset(Restaurant $restaurant, MenuPreset $preset): void
    {
        Recipe::where('restaurant_uuid', $restaurant->uuid)->whereIn('uuid', $preset->recipes)->update(['on_menu' => true]);
        Recipe::where('restaurant_uuid', $restaurant->uuid)->whereNotIn('uuid', $preset->recipes)->update(['on_menu' => false]);
    }

    /**
     * Gets the recipes that are on the menu
     * @param Restaurant $restaurant The restaurant
     * @return string[] The uuids of the recipes
     */
    private function getMenu(Restaurant $restaurant): array
    {
        return Recipe::where('restaurant_uuid', $restaurant->uuid)->where('on_menu', true)->pluck('uuid')->all();
    }
}
