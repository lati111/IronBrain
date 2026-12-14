<?php

namespace Tests\Feature\Api\DnD\Restaurant\ServiceApi;

use App\Enum\DnD\Restaurant\WorkStation;
use App\Models\DnD\Restaurant\Cooker;
use App\Models\DnD\Restaurant\Meal;
use App\Models\DnD\Restaurant\Recipe;
use App\Models\DnD\Restaurant\Restaurant;
use Illuminate\Testing\TestResponse;
use Tests\Feature\AbstractFeatureTester;
use Tests\Traits\DnD\RestaurantTestHelper;

/**
 * Covers hot and cold meals losing their temperature once out of a cooker and being reheated on one. The test recipe
 * is hot for 40 minutes and takes 20 on a cooker to get hot again, which costs 10 quality once fully lukewarm
 */
class ReheatTest extends AbstractFeatureTester
{
    use RestaurantTestHelper;

    private Restaurant $restaurant;
    private Recipe $recipe;
    private Cooker $stove;

    public function setUp(): void
    {
        parent::setUp();
        $this->restaurant = $this->createTestRestaurant($this->getAdminUser());
        $this->restaurant->current_time = '08:00';
        $this->restaurant->save();

        $this->recipe = $this->createTestRecipe($this->restaurant, 'Stew');
        $this->recipe->temperature = Recipe::TEMPERATURE_HOT;
        $this->recipe->temperature_for = 40;
        $this->recipe->temperature_time = 20;
        $this->recipe->reheat_penalty = 10;
        $this->recipe->save();
        $this->stove = $this->createTestCooker($this->restaurant, 2);
        $this->createTestEmployee($this->restaurant, WorkStation::COOKING, 'Chef');
    }

    private function act(string $action, Meal $meal, array $parameters = []): TestResponse
    {
        return $this->withHeaders(['Accept' => 'application/json'])
            ->actingAs($this->getAdminUser())
            ->post(route('api.dnd.restaurant.service.meal.' . $action, [
                'restaurant_uuid' => $this->restaurant->uuid,
                'meal_uuid'       => $meal->uuid,
            ]), $parameters);
    }

    private function advance(int $minutes): void
    {
        $this->restaurant->refresh();
        $this->restaurant->setNow($this->restaurant->getNow()->addMinutes($minutes));
        $this->restaurant->save();
    }

    /** Cooks a meal and puts it out to be served, then lets some minutes pass */
    private function createServedMeal(int $minutesAfter): Meal
    {
        $meal = $this->createTestMeal($this->restaurant, $this->recipe, Meal::STATUS_PREPPED);
        $this->act('cook', $meal, ['cooker_uuid' => $this->stove->uuid, 'slot' => 1])->assertOk();
        $this->finishMoves($this->restaurant);
        $this->advance(20);
        $this->act('serve', $meal)->assertOk();
        $this->finishMoves($this->restaurant);
        $this->advance($minutesAfter);
        return $meal;
    }

    private function reheat(Meal $meal, int $slot = 1): TestResponse
    {
        $response = $this->act('reheat', $meal, ['cooker_uuid' => $this->stove->uuid, 'slot' => $slot]);
        $this->finishMoves($this->restaurant);

        return $response;
    }

    private function describe(Meal $meal): array
    {
        $response = $this->withHeaders(['Accept' => 'application/json'])->actingAs($this->getAdminUser())
            ->get(route('api.dnd.restaurant.service.get', ['restaurant_uuid' => $this->restaurant->uuid]));
        return collect($response->json('data.meals'))->firstWhere('uuid', $meal->uuid);
    }

    //| temperature

    public function test_meals_lose_their_temperature_once_out_of_the_cooker(): void
    {
        $meal = $this->createServedMeal(20);

        $described = $this->describe($meal);

        $this->assertEquals([0.5, false], [$described['heat'], $described['lukewarm']]);
    }

    public function test_meals_go_lukewarm_once_their_temperature_time_passes(): void
    {
        $meal = $this->createServedMeal(40);

        $this->assertTrue($this->describe($meal)['lukewarm']);
    }

    //| reheating

    public function test_reheating_takes_less_time_the_hotter_the_meal_still_is(): void
    {
        $meal = $this->createServedMeal(20);

        $this->reheat($meal)->assertOk();

        $meal->refresh();
        $this->assertEquals([Meal::STATUS_COOKING, 10.0], [$meal->status, $meal->reheat_minutes]);
        $this->assertEquals($this->restaurant->fresh()->getNow()->addMinutes(10)->toDateTimeString(), $meal->cooking_ends_at->toDateTimeString());
    }

    public function test_reheating_costs_quality_by_how_lukewarm_the_meal_was(): void
    {
        $meal = $this->createServedMeal(20);

        $this->reheat($meal)->assertOk();

        $this->assertEquals(5.0, $meal->fresh()->reheat_loss);
    }

    public function test_a_reheated_meal_is_hot_again_and_keeps_its_age(): void
    {
        $meal = $this->createServedMeal(40);
        $finished = $meal->fresh()->finished_at;

        $this->reheat($meal)->assertOk();
        $this->advance(20);
        $this->act('serve', $meal)->assertOk();

        $meal->refresh();
        $this->assertEquals($finished->toDateTimeString(), $meal->finished_at->toDateTimeString());
        $this->assertEquals(1.0, $this->describe($meal)['heat']);
    }

    public function test_only_hot_or_cold_meals_can_be_reheated(): void
    {
        $this->recipe->temperature = null;
        $this->recipe->save();
        $meal = $this->createServedMeal(10);

        $this->reheat($meal)->assertBadRequest();
    }

    public function test_only_meals_waiting_to_be_served_can_be_reheated(): void
    {
        $meal = $this->createTestMeal($this->restaurant, $this->recipe, Meal::STATUS_PREPPED);

        $this->reheat($meal)->assertBadRequest();
    }

    public function test_expired_meals_cannot_be_reheated(): void
    {
        $meal = $this->createServedMeal(10);
        $expired = $meal->fresh();
        $expired->expires_at = $this->restaurant->fresh()->getNow()->subMinute();
        $expired->save();

        $this->reheat($meal)->assertBadRequest();
    }

    public function test_a_reheat_needs_a_free_slot(): void
    {
        $meal = $this->createServedMeal(10);
        $other = $this->createTestMeal($this->restaurant, $this->recipe, Meal::STATUS_PREPPED);
        $this->act('cook', $other, ['cooker_uuid' => $this->stove->uuid, 'slot' => 1])->assertOk();

        $this->reheat($meal, 1)->assertBadRequest();
    }
}
