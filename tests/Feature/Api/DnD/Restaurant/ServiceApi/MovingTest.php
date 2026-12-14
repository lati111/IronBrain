<?php

namespace Tests\Feature\Api\DnD\Restaurant\ServiceApi;

use App\Enum\DnD\Restaurant\WorkStation;
use App\Models\DnD\Restaurant\Cooker;
use App\Models\DnD\Restaurant\Employee;
use App\Models\DnD\Restaurant\Meal;
use App\Models\DnD\Restaurant\Recipe;
use App\Models\DnD\Restaurant\Restaurant;
use App\Models\DnD\Restaurant\Work;
use App\Service\DnD\Restaurant\ShiftService;
use Illuminate\Testing\TestResponse;
use Tests\Feature\AbstractFeatureTester;
use Tests\Traits\DnD\RestaurantTestHelper;

/**
 * Covers cooks moving meals into and out of the cookers, which takes a minute for every meal
 */
class MovingTest extends AbstractFeatureTester
{
    use RestaurantTestHelper;

    private Restaurant $restaurant;
    private Recipe $stew;
    private Cooker $stove;

    public function setUp(): void
    {
        parent::setUp();
        $this->restaurant = $this->createTestRestaurant($this->getAdminUser());
        app(ShiftService::class)->startService($this->restaurant, '12:00');
        $this->restaurant->refresh();

        $this->stew = $this->createTestRecipe($this->restaurant, 'Stew');
        $this->stove = $this->createTestCooker($this->restaurant, 2);
    }

    private function callService(string $route, array $parameters = [], array $routeParameters = []): TestResponse
    {
        return $this->withHeaders(['Accept' => 'application/json'])->actingAs($this->getAdminUser())
            ->postJson(route('api.dnd.restaurant.service.' . $route, array_merge(['restaurant_uuid' => $this->restaurant->uuid], $routeParameters)), $parameters);
    }

    private function getState(): TestResponse
    {
        return $this->withHeaders(['Accept' => 'application/json'])->actingAs($this->getAdminUser())
            ->get(route('api.dnd.restaurant.service.get', ['restaurant_uuid' => $this->restaurant->uuid]));
    }

    private function advance(int $minutes): void
    {
        $this->callService('time', ['advance' => $minutes])->assertOk();
    }

    private function hireCook(): Employee
    {
        return $this->createTestEmployee($this->restaurant, WorkStation::COOKING, 'Remy');
    }

    private function cook(int $slot = 1): Meal
    {
        $meal = $this->createTestMeal($this->restaurant, $this->stew, Meal::STATUS_PREPPED);
        $this->callService('meal.cook', ['cooker_uuid' => $this->stove->uuid, 'slot' => $slot], ['meal_uuid' => $meal->uuid])->assertOk();
        return $meal;
    }

    private function isMoving(Meal $meal): bool
    {
        $described = collect($this->getState()->json('data.meals'))->firstWhere('uuid', $meal->uuid);
        return $described['moving'];
    }

    public function test_a_meal_moves_at_once_without_a_cook(): void
    {
        $meal = $this->cook();

        $this->assertFalse($this->isMoving($meal));
        $this->assertEquals(0, Work::where('station', WorkStation::MOVING->value)->count());
    }

    public function test_a_meal_is_in_the_cooker_while_it_is_moved(): void
    {
        $this->hireCook();
        $meal = $this->cook();

        $this->assertEquals(Meal::STATUS_COOKING, $meal->fresh()->status);
        $this->assertTrue($this->isMoving($meal));
    }

    public function test_a_moving_meal_reports_the_minutes_left(): void
    {
        $this->hireCook();
        $meal = $this->cook();

        $described = collect($this->getState()->json('data.meals'))->firstWhere('uuid', $meal->uuid);
        $this->assertEquals(1, $described['moving_minutes_left']);
    }

    public function test_cooking_starts_when_the_cook_has_moved_the_meal(): void
    {
        $this->hireCook();
        $meal = $this->cook();

        $this->advance(20);
        $this->assertEquals(Meal::STATUS_COOKING, $meal->fresh()->getStatusAt($this->restaurant->fresh()->getNow()));
        $this->assertFalse($this->isMoving($meal));

        $this->advance(1);
        $this->assertEquals(Meal::STATUS_DONE, $meal->fresh()->getStatusAt($this->restaurant->fresh()->getNow()));
    }

    public function test_meals_moved_together_take_a_minute_in_total(): void
    {
        $this->hireCook();
        $first = $this->cook(1);
        $second = $this->cook(2);

        $this->advance(1);

        $this->assertFalse($this->isMoving($first));
        $this->assertFalse($this->isMoving($second));
    }

    public function test_a_meal_taken_out_of_the_cooker_cools_off_once_it_is_moved(): void
    {
        $meal = $this->cook();
        $this->advance(20);
        $this->hireCook();

        $this->callService('meal.serve', [], ['meal_uuid' => $meal->uuid])->assertOk();

        $this->assertEquals(Meal::STATUS_SERVING, $meal->fresh()->status);
        $this->assertNull($meal->fresh()->cooled_at);
        $this->assertTrue($this->isMoving($meal));

        $this->advance(1);
        $this->assertNotNull($meal->fresh()->cooled_at);
        $this->assertFalse($this->isMoving($meal));
    }
}
