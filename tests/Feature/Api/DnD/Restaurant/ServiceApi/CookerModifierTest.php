<?php

namespace Tests\Feature\Api\DnD\Restaurant\ServiceApi;

use App\Enum\DnD\Restaurant\CookerType;
use App\Enum\DnD\Restaurant\WorkStation;
use App\Models\DnD\Restaurant\Cooker;
use App\Models\DnD\Restaurant\Meal;
use App\Models\DnD\Restaurant\Recipe;
use App\Models\DnD\Restaurant\Restaurant;
use Illuminate\Testing\TestResponse;
use Tests\Feature\AbstractFeatureTester;
use Tests\Traits\DnD\RestaurantTestHelper;

/** Covers recipes that need a type of cooker, and cooker modifiers that make a cooker act as another type */
class CookerModifierTest extends AbstractFeatureTester
{
    use RestaurantTestHelper;

    private Restaurant $restaurant;
    private Recipe $bread;
    private Cooker $stove;

    public function setUp(): void
    {
        parent::setUp();
        $this->restaurant = $this->createTestRestaurant($this->getAdminUser());
        $this->restaurant->current_time = '08:00';
        $this->restaurant->save();

        $this->bread = $this->createTestRecipe($this->restaurant, 'Bread');
        $this->bread->cooker_type = CookerType::OVEN;
        $this->bread->save();

        $this->stove = $this->createTestCooker($this->restaurant);
        $this->createTestEmployee($this->restaurant, WorkStation::COOKING, 'Chef');
    }

    private function cook(Cooker $cooker, array $parameters = [], ?Recipe $recipe = null): TestResponse
    {
        $meal = $this->createTestMeal($this->restaurant, $recipe ?? $this->bread, Meal::STATUS_PREPPED);
        $meal->portions_left = 1;
        $meal->save();

        $response = $this->withHeaders(['Accept' => 'application/json'])
            ->actingAs($this->getAdminUser())
            ->post(route('api.dnd.restaurant.service.meal.cook', [
                'restaurant_uuid' => $this->restaurant->uuid,
                'meal_uuid'       => $meal->uuid,
            ]), array_merge(['cooker_uuid' => $cooker->uuid, 'slot' => 1], $parameters));
        $this->finishMoves($this->restaurant);

        return $response;
    }

    public function test_a_cooker_of_the_needed_type_cooks_the_recipe(): void
    {
        $oven = $this->createTestCooker($this->restaurant, 1, 'Oven', CookerType::OVEN);

        $this->cook($oven)->assertOk();
    }

    public function test_a_recipe_without_a_cooker_type_cooks_in_any_cooker(): void
    {
        $this->bread->cooker_type = null;
        $this->bread->save();

        $this->cook($this->stove)->assertOk();
    }

    public function test_a_cooker_of_another_type_cannot_cook_the_recipe(): void
    {
        $response = $this->cook($this->stove);

        $response->assertBadRequest();
        $this->assertEquals('Bread needs oven, which Stove isn\'t', $response->json('message'));
    }

    public function test_a_modifier_lets_a_stove_cook_an_oven_recipe(): void
    {
        $pot = $this->createTestModifier($this->restaurant, CookerType::STOVE, CookerType::OVEN);

        $response = $this->cook($this->stove, ['modifier_uuid' => $pot->uuid]);

        $response->assertOk();
        $meal = Meal::where('cooker_uuid', $this->stove->uuid)->first();
        $this->assertNotNull($meal);
        $this->assertContains($pot->uuid, array_column($meal->equipment, 'equipment_uuid'));
    }

    public function test_a_modifiers_conversion_rate_lengthens_cooking_and_costs_quality(): void
    {
        $pot = $this->createTestModifier($this->restaurant, CookerType::STOVE, CookerType::OVEN);
        $pot->conversion_rate = 80;
        $pot->save();

        $this->cook($this->stove, ['modifier_uuid' => $pot->uuid])->assertOk();

        $meal = Meal::where('cooker_uuid', $this->stove->uuid)->first();
        $this->assertEquals(80, $meal->conversion_rate);
        // The recipe cooks in 20 minutes, which takes 20% longer
        $this->assertEquals('08:24', $meal->cooking_ends_at->format('H:i'));
        $meal->prep_quality = 10;
        $this->assertEquals(-2, $meal->getQualityStages()['conversion']);
    }

    public function test_a_variant_modifier_takes_the_conversion_rate_of_its_base(): void
    {
        $pot = $this->createTestModifier($this->restaurant, CookerType::STOVE, CookerType::OVEN);
        $pot->conversion_rate = 50;
        $pot->save();
        $variant = $this->createTestModifier($this->restaurant, CookerType::STOVE, CookerType::OVEN, 1, 'Small baking pot');
        $variant->parent_uuid = $pot->uuid;
        $variant->conversion_rate = null;
        $variant->save();

        $this->cook($this->stove, ['modifier_uuid' => $variant->uuid])->assertOk();

        $this->assertEquals(50, Meal::where('cooker_uuid', $this->stove->uuid)->first()->conversion_rate);
    }

    public function test_cooking_without_a_modifier_converts_nothing(): void
    {
        $this->bread->cooker_type = null;
        $this->bread->save();

        $this->cook($this->stove)->assertOk();

        $meal = Meal::where('cooker_uuid', $this->stove->uuid)->first();
        $this->assertEquals('08:20', $meal->cooking_ends_at->format('H:i'));
        $this->assertEquals(0, $meal->getQualityStages()['conversion']);
    }

    public function test_a_modifier_for_another_type_of_cooker_is_refused(): void
    {
        $pot = $this->createTestModifier($this->restaurant, CookerType::GRILL, CookerType::OVEN);

        $this->cook($this->stove, ['modifier_uuid' => $pot->uuid])->assertBadRequest();
    }

    public function test_a_modifier_that_makes_the_wrong_type_is_refused(): void
    {
        $pot = $this->createTestModifier($this->restaurant, CookerType::STOVE, CookerType::GRILL);

        $this->cook($this->stove, ['modifier_uuid' => $pot->uuid])->assertBadRequest();
    }

    public function test_equipment_that_is_not_a_modifier_is_refused(): void
    {
        $ladle = $this->createTestEquipment($this->restaurant, 1, 'Ladle', false);
        $this->ownEquipment($this->restaurant, $ladle, 1);

        $this->cook($this->stove, ['modifier_uuid' => $ladle->uuid])->assertBadRequest();
    }

    public function test_an_unknown_modifier_is_not_found(): void
    {
        $this->cook($this->stove, ['modifier_uuid' => '00000000-0000-0000-0000-000000000000'])->assertNotFound();
    }
}
