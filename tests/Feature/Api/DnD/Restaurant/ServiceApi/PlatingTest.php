<?php

namespace Tests\Feature\Api\DnD\Restaurant\ServiceApi;

use App\Enum\DnD\Restaurant\EquipmentCategory;
use App\Enum\DnD\Restaurant\EquipmentStage;
use App\Enum\DnD\Restaurant\WorkStation;
use App\Models\DnD\Restaurant\Employee;
use App\Models\DnD\Restaurant\Equipment;
use App\Models\DnD\Restaurant\Meal;
use App\Models\DnD\Restaurant\Recipe;
use App\Models\DnD\Restaurant\Restaurant;
use App\Models\DnD\Restaurant\ServedMeal;
use App\Service\DnD\Restaurant\ShiftService;
use Illuminate\Testing\TestResponse;
use Tests\Feature\AbstractFeatureTester;
use Tests\Traits\DnD\RestaurantTestHelper;

/**
 * Covers plating portions: how long it takes, who does it, the serving tools and swift mode
 */
class PlatingTest extends AbstractFeatureTester
{
    use RestaurantTestHelper;

    private Restaurant $restaurant;
    private Recipe $soup;

    public function setUp(): void
    {
        parent::setUp();
        $this->restaurant = $this->createTestRestaurant($this->getAdminUser());
        app(ShiftService::class)->startService($this->restaurant, '12:00');
        $this->restaurant->refresh();

        $this->soup = $this->createTestRecipe($this->restaurant, 'Soup');
        $this->soup->plating_speed = 0.4;
        $this->soup->save();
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

    private function hire(WorkStation $station, float $skill = 1, string $name = 'Sam'): Employee
    {
        $employee = $this->createTestEmployee($this->restaurant, $station, $name);
        $employee->plating_skill = $skill;
        $employee->save();
        return $employee;
    }

    /** Puts a finished meal with a number of portions on the pass, ready to be plated */
    private function finishedMeal(Recipe $recipe, int $portions, array $equipment = []): Meal
    {
        $meal = $this->createTestMeal($this->restaurant, $recipe, Meal::STATUS_SERVING);
        $meal->portions_left = $portions;
        $meal->quality = 10;
        $meal->finished_at = $this->restaurant->fresh()->getNow();
        $meal->equipment = $equipment;
        $meal->save();
        return $meal;
    }

    private function plate(Meal $meal, int $times): void
    {
        for ($index = 0; $index < $times; $index++) {
            $this->callService('meal.plate', [], ['meal_uuid' => $meal->uuid])->assertOk();
        }
    }

    private function platedCount(Recipe $recipe): int
    {
        return ServedMeal::where('recipe_uuid', $recipe->uuid)->whereNotNull('plated_at')->count();
    }

    private function createTool(string $name): Equipment
    {
        $tool = $this->createTestEquipment($this->restaurant, 1, $name, false);
        $tool->category = EquipmentCategory::SERVING_TOOL;
        $tool->save();
        $this->ownEquipment($this->restaurant, $tool, 1);
        return $tool;
    }

    private function toolEntry(Equipment $tool): array
    {
        return ['equipment_uuid' => $tool->uuid, 'amount' => 1, 'stage' => EquipmentStage::SERVING->value, 'container' => false];
    }

    //| time

    public function test_two_soups_of_four_tenths_take_a_minute(): void
    {
        $this->hire(WorkStation::SERVING);
        $this->plate($this->finishedMeal($this->soup, 2), 2);

        $this->assertEquals(0, $this->platedCount($this->soup));
        $this->advance(1);

        $this->assertEquals(2, $this->platedCount($this->soup));
    }

    public function test_six_soups_of_four_tenths_take_three_minutes(): void
    {
        $this->hire(WorkStation::SERVING);
        $this->plate($this->finishedMeal($this->soup, 6), 6);

        $this->advance(2);
        $this->assertEquals(5, $this->platedCount($this->soup));

        $this->advance(1);
        $this->assertEquals(6, $this->platedCount($this->soup));
    }

    public function test_plating_goes_on_across_different_recipes(): void
    {
        $stew = $this->createTestRecipe($this->restaurant, 'Stew');
        $stew->plating_speed = 0.6;
        $stew->save();
        $this->hire(WorkStation::SERVING);
        $this->plate($this->finishedMeal($this->soup, 1), 1);
        $this->plate($this->finishedMeal($stew, 1), 1);

        $this->advance(1);

        $this->assertEquals(1, $this->platedCount($this->soup));
        $this->assertEquals(1, $this->platedCount($stew));
    }

    public function test_a_recipe_without_plating_time_is_plated_at_once(): void
    {
        $this->soup->plating_speed = 0;
        $this->soup->save();
        $this->plate($this->finishedMeal($this->soup, 1), 1);

        $this->assertEquals(1, $this->platedCount($this->soup));
    }

    //| quality

    public function test_the_plating_skill_is_added_as_quality(): void
    {
        $this->hire(WorkStation::SERVING, 3);
        $this->plate($this->finishedMeal($this->soup, 1), 1);
        $this->advance(1);

        $plate = ServedMeal::where('recipe_uuid', $this->soup->uuid)->first();
        $this->assertEquals(3, $plate->quality_stages['plating']);
        $this->assertEquals(13, $plate->quality);
    }

    public function test_a_cook_at_prep_plates_at_half_speed_and_with_half_the_skill(): void
    {
        $this->soup->plating_speed = 1;
        $this->soup->save();
        $this->hire(WorkStation::PREP, 4);
        $this->plate($this->finishedMeal($this->soup, 1), 1);

        $this->advance(1);
        $this->assertEquals(0, $this->platedCount($this->soup));

        $this->advance(1);
        $this->assertEquals(2, ServedMeal::where('recipe_uuid', $this->soup->uuid)->first()->quality_stages['plating']);
    }

    public function test_serving_staff_plate_before_those_at_prep(): void
    {
        $this->soup->plating_speed = 1;
        $this->soup->save();
        $this->hire(WorkStation::PREP, 4, 'Prep');
        $this->hire(WorkStation::SERVING, 2, 'Server');
        $this->plate($this->finishedMeal($this->soup, 1), 1);

        $this->advance(1);

        $this->assertEquals(2, ServedMeal::where('recipe_uuid', $this->soup->uuid)->first()->quality_stages['plating']);
    }

    //| swift mode

    public function test_swift_mode_toggles(): void
    {
        $this->callService('serving.swift', ['swift' => true])->assertOk();
        $this->assertTrue($this->restaurant->fresh()->swift_plating);
        $this->assertTrue($this->getState()->json('data.swift_plating'));

        $this->callService('serving.swift', ['swift' => false])->assertOk();
        $this->assertFalse($this->restaurant->fresh()->swift_plating);
    }

    public function test_swift_mode_gives_speed_instead_of_quality(): void
    {
        $this->soup->plating_speed = 1;
        $this->soup->save();
        $this->callService('serving.swift', ['swift' => true])->assertOk();
        $this->hire(WorkStation::SERVING, 2);
        $this->plate($this->finishedMeal($this->soup, 4), 4);

        $this->advance(1);

        $this->assertEquals(2, $this->platedCount($this->soup));
        $plate = ServedMeal::where('recipe_uuid', $this->soup->uuid)->whereNotNull('plated_at')->first();
        $this->assertEquals(10, $plate->quality);
        $this->assertArrayNotHasKey('plating', $plate->quality_stages ?? []);
    }

    //| serving tools

    public function test_a_serving_tool_stays_in_use_for_portions_of_the_same_recipe_and_is_dirty_after(): void
    {
        $ladle = $this->createTool('Ladle');
        $this->hire(WorkStation::SERVING);
        $this->plate($this->finishedMeal($this->soup, 3, [$this->toolEntry($ladle)]), 3);

        $this->advance(2);
        $this->assertEquals(3, $this->platedCount($this->soup));

        $ladle->refresh();
        $this->assertEquals(0, $ladle->amount_in_use);
        $this->assertEquals(1, $ladle->amount_dirty);
    }

    public function test_a_recipe_waits_for_a_serving_tool_that_is_dirty(): void
    {
        $ladle = $this->createTool('Ladle');
        $stew = $this->createTestRecipe($this->restaurant, 'Stew');
        $stew->plating_speed = 0.4;
        $stew->save();
        $this->hire(WorkStation::SERVING);
        $this->plate($this->finishedMeal($this->soup, 2, [$this->toolEntry($ladle)]), 2);
        $this->plate($this->finishedMeal($stew, 1, [$this->toolEntry($ladle)]), 1);

        $this->advance(5);
        $this->assertEquals(2, $this->platedCount($this->soup));
        $this->assertEquals(0, $this->platedCount($stew));

        $ladle->refresh();
        $ladle->amount_dirty = 0;
        $ladle->save();
        $this->advance(1);
        $this->assertEquals(1, $this->platedCount($stew));
    }

    //| statuses

    public function test_plates_are_listed_as_plating_and_then_ready(): void
    {
        $this->hire(WorkStation::SERVING);
        $this->plate($this->finishedMeal($this->soup, 1), 1);

        $this->assertEquals('plating', $this->getState()->json('data.plates.0.status'));

        $this->advance(1);
        $this->assertEquals('ready', $this->getState()->json('data.plates.0.status'));
    }

    public function test_plating_reports_the_progress_of_the_serving_area(): void
    {
        $this->hire(WorkStation::SERVING);
        $this->plate($this->finishedMeal($this->soup, 1), 1);

        $this->assertEquals(0, $this->getState()->json('data.serving_progress'));
        $this->assertNotNull($this->getState()->json('data.plates.0.plating_minutes_left'));

        $this->advance(1);
        $this->assertNull($this->getState()->json('data.serving_progress'));
    }

    public function test_a_plate_can_be_scrapped_while_it_is_plated(): void
    {
        $this->plate($this->finishedMeal($this->soup, 1), 1);
        $plate = ServedMeal::where('recipe_uuid', $this->soup->uuid)->first();

        $this->callService('plate.scrap', [], ['plate_uuid' => $plate->uuid])->assertOk();

        $this->assertEquals(0, ServedMeal::count());
        $this->advance(1);
        $this->assertEquals(0, ServedMeal::count());
    }
}
