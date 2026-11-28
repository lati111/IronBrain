<?php

namespace Tests\Feature\Api\DnD\Restaurant\InventoryApi;

use App\Models\DnD\Restaurant\MenuPreset;
use App\Models\DnD\Restaurant\Recipe;
use App\Models\DnD\Restaurant\Restaurant;
use Tests\Feature\Api\AbstractApiFeatureTester;
use Tests\Traits\DnD\RestaurantTestHelper;

class MenuTest extends AbstractApiFeatureTester
{
    use RestaurantTestHelper;

    private Restaurant $restaurant;

    public function setUp(): void
    {
        parent::setUp();
        $this->restaurant = $this->createTestRestaurant($this->getAdminUser());
    }

    protected function getOperationType(): string
    {
        return 'POST';
    }

    protected function getRoute(): string
    {
        return route('api.dnd.restaurant.inventory.menu.recipes', ['restaurant_uuid' => $this->restaurant->uuid]);
    }

    protected function getModel(): MenuPreset
    {
        return new MenuPreset();
    }

    private function postMenu(string $name, array $parameters = [], array $route = []): \Illuminate\Testing\TestResponse
    {
        $route = array_merge(['restaurant_uuid' => $this->restaurant->uuid], $route);
        return $this->getHttpClient($this->getAdminUser())->post(route($name, $route), $parameters);
    }

    /** Saves a preset named Soups with the recipes */
    private function createPreset(array $recipes): MenuPreset
    {
        $preset = new MenuPreset();
        $preset->restaurant_uuid = $this->restaurant->uuid;
        $preset->name = 'Soups';
        $preset->recipes = $recipes;
        $preset->save();
        return $preset;
    }

    private function isOnMenu(Recipe $recipe): bool
    {
        return (bool)Recipe::where('uuid', $recipe->uuid)->value('on_menu');
    }

    //| validation tests

    public function test_recipes_are_required(): void
    {
        $this->postMenu('api.dnd.restaurant.inventory.menu.recipes', ['on_menu' => true])->assertBadRequest();
    }

    public function test_preset_name_is_required(): void
    {
        $this->postMenu('api.dnd.restaurant.inventory.menu.preset.create')->assertBadRequest();
        $this->assertEquals(0, MenuPreset::count());
    }

    //| recipe tests

    public function test_recipes_start_on_the_menu(): void
    {
        $this->assertTrue($this->isOnMenu($this->createTestRecipe($this->restaurant)));
    }

    public function test_recipes_are_taken_off_and_put_back_on_the_menu(): void
    {
        $stew = $this->createTestRecipe($this->restaurant, 'Stew');
        $soup = $this->createTestRecipe($this->restaurant, 'Soup');

        $response = $this->postMenu('api.dnd.restaurant.inventory.menu.recipes', ['recipes' => [$stew->uuid], 'on_menu' => false]);

        $response->assertOk();
        $this->assertFalse($this->isOnMenu($stew));
        $this->assertTrue($this->isOnMenu($soup));
        $this->assertFalse(collect($response->json('data.inventory.recipes'))->firstWhere('uuid', $stew->uuid)['on_menu']);

        $this->postMenu('api.dnd.restaurant.inventory.menu.recipes', ['recipes' => [$stew->uuid], 'on_menu' => true]);
        $this->assertTrue($this->isOnMenu($stew));
    }

    public function test_recipes_of_another_restaurant_are_left_alone(): void
    {
        $other = $this->createTestRestaurant($this->getAdminUser(), 'Other');
        $recipe = $this->createTestRecipe($other);

        $this->postMenu('api.dnd.restaurant.inventory.menu.recipes', ['recipes' => [$recipe->uuid], 'on_menu' => false]);

        $this->assertTrue($this->isOnMenu($recipe));
    }

    //| preset tests

    public function test_preset_saves_the_recipes_on_the_menu(): void
    {
        $stew = $this->createTestRecipe($this->restaurant, 'Stew');
        $soup = $this->createTestRecipe($this->restaurant, 'Soup');
        $this->postMenu('api.dnd.restaurant.inventory.menu.recipes', ['recipes' => [$soup->uuid], 'on_menu' => false]);

        $response = $this->postMenu('api.dnd.restaurant.inventory.menu.preset.create', ['name' => 'Winter']);

        $response->assertCreated();
        $preset = MenuPreset::where('uuid', $response->json('data.uuid'))->first();
        $this->assertEquals('Winter', $preset->name);
        $this->assertEquals([$stew->uuid], $preset->recipes);
        $this->assertEquals('Winter', $response->json('data.inventory.menu_presets.0.name'));
    }

    public function test_preset_is_loaded(): void
    {
        $stew = $this->createTestRecipe($this->restaurant, 'Stew');
        $soup = $this->createTestRecipe($this->restaurant, 'Soup');
        $preset = $this->createPreset([$soup->uuid]);

        $this->postMenu('api.dnd.restaurant.inventory.menu.preset.load', [], ['preset_uuid' => $preset->uuid])->assertOk();

        $this->assertFalse($this->isOnMenu($stew));
        $this->assertTrue($this->isOnMenu($soup));
    }

    public function test_preset_is_updated_to_the_current_menu(): void
    {
        $stew = $this->createTestRecipe($this->restaurant, 'Stew');
        $soup = $this->createTestRecipe($this->restaurant, 'Soup');
        $preset = $this->createPreset([$soup->uuid]);
        $this->postMenu('api.dnd.restaurant.inventory.menu.recipes', ['recipes' => [$soup->uuid], 'on_menu' => false]);

        $this->postMenu('api.dnd.restaurant.inventory.menu.preset.update', [], ['preset_uuid' => $preset->uuid])->assertOk();

        $this->assertEquals([$stew->uuid], $preset->fresh()->recipes);
    }
}
