<?php

namespace Tests\Feature\Api\DnD\Restaurant\ServiceApi;

use App\Enum\DnD\Restaurant\EquipmentStage;
use App\Enum\DnD\Restaurant\WorkStation;
use App\Models\DnD\Restaurant\Employee;
use App\Models\DnD\Restaurant\Cooker;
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
 * Covers cooking and the quality it adds: meals cook with or without a cook, and the best cook there adds their
 * cooking quality for the share of the time they were, or half of it while busy prepping. The share of the cooking
 * nobody was there takes that share off the true quality, and a meal left done without a cook burns. The stew cooks in
 * 20 minutes and preps in 10, and the service starts at 12:00
 */
class CookingAreaTest extends AbstractFeatureTester
{
    use RestaurantTestHelper;

    private Restaurant $restaurant;
    private Recipe $stew;
    private Cooker $stove;
    private Employee $chef;

    public function setUp(): void
    {
        parent::setUp();
        $this->restaurant = $this->createTestRestaurant($this->getAdminUser());
        app(ShiftService::class)->startService($this->restaurant, '12:00');
        $this->restaurant->refresh();

        $this->stew = $this->createTestRecipe($this->restaurant, 'Stew');
        $this->stove = $this->createTestCooker($this->restaurant);
        $this->chef = $this->createTestEmployee($this->restaurant, null, 'Chef');
    }

    private function callService(string $route, array $parameters = [], array $routeParameters = []): TestResponse
    {
        return $this->withHeaders(['Accept' => 'application/json'])->actingAs($this->getAdminUser())
            ->postJson(route('api.dnd.restaurant.service.' . $route, array_merge(['restaurant_uuid' => $this->restaurant->uuid], $routeParameters)), $parameters);
    }

    private function cookStew(): Meal
    {
        $meal = $this->createTestMeal($this->restaurant, $this->stew, Meal::STATUS_PREPPED);
        $this->callService('meal.cook', ['cooker_uuid' => $this->stove->uuid, 'slot' => 1], ['meal_uuid' => $meal->uuid])->assertOk();
        $this->finishMoves($this->restaurant);
        return $meal;
    }

    private function assign(Employee $employee, ?string ...$stations): void
    {
        $this->callService('employee.assign', array_filter(['station' => $stations[0] ?? null]), ['employee_uuid' => $employee->uuid])->assertOk();
        if (isset($stations[1])) {
            $this->callService('employee.assign', ['station' => $stations[1], 'combine' => true], ['employee_uuid' => $employee->uuid])->assertOk();
        }
    }

    private function advance(int $minutes): void
    {
        $this->callService('time', ['advance' => $minutes])->assertOk();
    }

    private function hireCook(string $name, int $cookingQuality): Employee
    {
        $cook = $this->createTestEmployee($this->restaurant, WorkStation::COOKING, $name);
        $cook->cooking_quality = $cookingQuality;
        $cook->save();
        return $cook;
    }

    private function getStatus(Meal $meal): string
    {
        return $meal->fresh()->getStatusAt($this->restaurant->fresh()->getNow());
    }

    private function getStage(Meal $meal, string $stage): float
    {
        return $meal->fresh()->getQualityStages()[$stage];
    }

    private function roll(Meal $meal, int $quality): void
    {
        $meal = $meal->fresh();
        $meal->quality = $quality;
        $meal->save();
    }

    //| cooking without a cook

    public function test_meals_cook_without_anyone_in_the_cooking_area(): void
    {
        $meal = $this->cookStew();

        $this->advance(20);

        $this->assertEquals(Meal::STATUS_DONE, $this->getStatus($meal));
    }

    public function test_cooking_without_a_cook_takes_off_all_the_true_quality(): void
    {
        $meal = $this->cookStew();
        $this->advance(20);
        $this->roll($meal, 16);

        $this->assertEquals(-16, $this->getStage($meal, 'absence'));
    }

    public function test_the_absence_follows_how_long_nobody_was_there(): void
    {
        $meal = $this->cookStew();
        $this->advance(5);
        $this->assign($this->chef, 'cooking');
        $this->advance(15);
        $this->roll($meal, 16);

        // A quarter of the time nobody was there, and the cook without any skill adds nothing
        $this->assertEquals(Meal::STATUS_DONE, $this->getStatus($meal));
        $this->assertEquals(0, $this->getStage($meal, 'cooking'));
        $this->assertEquals(-4, $this->getStage($meal, 'absence'));
    }

    public function test_the_absence_counts_what_the_cook_added(): void
    {
        $meal = $this->cookStew();
        $meal->quality = 16;
        $meal->cooking_minutes = 20;
        $meal->cooking_absent = 2;
        $meal->cooking_skill = 18 * 4;

        // A +4 cook there 90% of the time adds 3.6, and the 10% nobody was there takes 10% of the 19.6 off
        $this->assertEquals(3.6, $meal->getQualityStages()['cooking']);
        $this->assertEquals(-1.96, $meal->getQualityStages()['absence']);
        $this->assertEquals(17.64, $meal->getServedQuality());
    }

    public function test_a_meal_nobody_cooks_can_be_skipped(): void
    {
        $meal = $this->cookStew();

        $this->callService('meal.skip', [], ['meal_uuid' => $meal->uuid])->assertOk();

        $this->assertEquals(Meal::STATUS_DONE, $this->getStatus($meal));
    }

    //| burning

    public function test_a_meal_left_done_without_a_cook_burns(): void
    {
        $meal = $this->cookStew();

        $this->advance(25);

        $this->assertEquals(-10, $this->getStage($meal, 'burnt'));
    }

    public function test_a_meal_stops_burning_once_a_cook_is_there(): void
    {
        $meal = $this->cookStew();
        $this->advance(20);
        $this->advance(5);
        $this->assign($this->chef, 'cooking');

        $this->advance(5);

        $this->assertEquals(-10, $this->getStage($meal, 'burnt'));
    }

    public function test_a_meal_done_with_a_cook_there_does_not_burn(): void
    {
        $this->hireCook('Remy', 3);
        $meal = $this->cookStew();

        $this->advance(30);

        $this->assertEquals(0, $this->getStage($meal, 'burnt'));
    }

    public function test_a_meal_done_with_a_cook_there_does_not_burn_once_the_cook_leaves(): void
    {
        $cook = $this->hireCook('Remy', 3);
        $meal = $this->cookStew();
        $this->advance(20);
        $this->assign($cook);

        $this->advance(10);

        $this->assertEquals(0, $this->getStage($meal, 'burnt'));
    }

    //| the cook's skill

    public function test_a_cook_adds_their_cooking_quality_over_the_time_they_cook(): void
    {
        $this->hireCook('Remy', 10);
        $meal = $this->cookStew();

        $this->advance(20);

        $this->assertEquals(10, $this->getStage($meal, 'cooking'));
    }

    public function test_the_skill_only_counts_for_the_time_the_cook_was_there(): void
    {
        $remy = $this->createTestEmployee($this->restaurant, null, 'Remy');
        $remy->cooking_quality = 10;
        $remy->save();
        $meal = $this->cookStew();

        $this->advance(10);
        $this->assign($remy, 'cooking');
        $this->advance(10);

        $this->assertEquals(5, $this->getStage($meal, 'cooking'));
    }

    public function test_the_best_cook_counts(): void
    {
        $this->hireCook('Remy', 10);
        $this->hireCook('Linguini', 4);
        $meal = $this->cookStew();

        $this->advance(20);

        $this->assertEquals(10, $this->getStage($meal, 'cooking'));
    }

    public function test_a_cook_taking_over_adds_their_skill_for_their_share(): void
    {
        $remy = $this->hireCook('Remy', 3);
        $linguini = $this->createTestEmployee($this->restaurant, null, 'Linguini');
        $linguini->cooking_quality = 2;
        $linguini->save();
        $meal = $this->cookStew();

        $this->advance(10);
        $this->assign($remy);
        $this->assign($linguini, 'cooking');
        $this->advance(10);

        // Half the time +3 and half the time +2
        $this->assertEquals(2.5, $this->getStage($meal, 'cooking'));
        $this->assertEquals(0, $this->getStage($meal, 'absence'));
    }

    //| a cook busy prepping

    private function prepAlongside(): void
    {
        $prepped = $this->createTestMeal($this->restaurant, $this->stew);
        $this->callService('meal.prepare', [], ['meal_uuid' => $prepped->uuid])->assertOk();
    }

    public function test_a_cook_busy_prepping_adds_half_their_skill(): void
    {
        // Prepping at half speed while cooking takes 20 minutes, which the cook is busy for all of
        $this->chef->cooking_quality = 3;
        $this->chef->save();
        $this->assign($this->chef, 'prep', 'cooking');
        $this->prepAlongside();
        $meal = $this->cookStew();

        $this->advance(20);

        $this->assertEquals(1.5, $this->getStage($meal, 'cooking'));
        $this->assertEquals(0, $this->getStage($meal, 'absence'));
    }

    public function test_another_cook_counts_when_better_than_the_busy_one(): void
    {
        $this->chef->cooking_quality = 3;
        $this->chef->save();
        $this->assign($this->chef, 'prep', 'cooking');
        $this->hireCook('Linguini', 2);
        $this->prepAlongside();
        $meal = $this->cookStew();

        $this->advance(20);

        $this->assertEquals(2, $this->getStage($meal, 'cooking'));
    }

    public function test_a_cook_not_busy_prepping_adds_their_full_skill(): void
    {
        $this->chef->cooking_quality = 3;
        $this->chef->save();
        $this->assign($this->chef, 'prep', 'cooking');
        $meal = $this->cookStew();

        $this->advance(20);

        $this->assertEquals(3, $this->getStage($meal, 'cooking'));
    }

    //| prep

    public function test_prep_adds_the_best_prep_quality_there(): void
    {
        $this->chef->prep_quality = 2;
        $this->chef->save();
        $this->assign($this->chef, 'prep');
        $meal = $this->createTestMeal($this->restaurant, $this->stew);

        $this->callService('meal.prepare', [], ['meal_uuid' => $meal->uuid])->assertOk();
        $this->advance(10);

        $this->assertEquals(Meal::STATUS_PREPPED, $meal->fresh()->status);
        $this->assertEquals(2, $this->getStage($meal, 'prep'));
    }

    //| served quality

    public function test_the_quality_served_adds_up_the_stages(): void
    {
        $this->stew->difficulty = 5;
        $this->stew->save();
        $meal = $this->cookStew();
        $meal->quality = 10;
        $meal->prep_quality = 2;
        $meal->prep_equipment_bonus = 1;
        $meal->equipment_bonus = 3;
        $meal->quality_bonus = 2;
        $meal->ingredient_quality = 1;
        $meal->cooking_minutes = 20;
        $meal->cooking_absent = 10;

        // A true quality of 12, of which half is lost to the absence, less the difficulty of 5, and 7 bonus quality
        $this->assertEquals(-6, $meal->getQualityStages()['absence']);
        $this->assertEquals(12 - 6 - 5 + 1 + 3 + 2 + 1, $meal->getServedQuality());
    }

    public function test_a_meal_short_of_its_difficulty_is_substandard(): void
    {
        $this->stew->difficulty = 10;
        $this->stew->save();
        $this->hireCook('Remy', 0);
        $meal = $this->cookStew();
        $meal->ingredient_difficulty = 2;
        $meal->save();
        $this->advance(20);

        $this->roll($meal, 11);
        $this->assertTrue($meal->fresh()->isSubstandard());

        $this->roll($meal, 12);
        $this->assertFalse($meal->fresh()->isSubstandard());
    }

    public function test_a_substandard_meal_can_not_be_plated(): void
    {
        $this->stew->difficulty = 10;
        $this->stew->save();
        $this->hireCook('Remy', 0);
        $meal = $this->cookStew();
        $this->advance(20);
        $this->roll($meal, 5);

        $this->callService('meal.plate', [], ['meal_uuid' => $meal->uuid])->assertBadRequest();
    }

    //| equipment

    public function test_equipment_adds_its_bonus_to_the_meal_it_cooks(): void
    {
        $pot = $this->createTestEquipment($this->restaurant, 1, 'Pot', false);
        $pot->quality_bonus = 2;
        $pot->save();
        $plain = $this->createTestEquipment($this->restaurant, 1, 'Spoon', false);
        $this->ownEquipment($this->restaurant, $pot, 2);
        $this->ownEquipment($this->restaurant, $plain, 2);
        $this->stove->quality_bonus = 1;
        $this->stove->save();

        $meal = $this->createTestMeal($this->restaurant, $this->stew, Meal::STATUS_PREPPED);
        $meal->equipment = array_map(fn (Equipment $piece) => ['equipment_uuid' => $piece->uuid, 'amount' => 2, 'stage' => EquipmentStage::COOKING->value, 'container' => false],
            [$pot, $plain]);
        $meal->save();
        $this->callService('meal.cook', ['cooker_uuid' => $this->stove->uuid, 'slot' => 1], ['meal_uuid' => $meal->uuid])->assertOk();
        $this->finishMoves($this->restaurant);

        // Each piece counts once, whatever the amount, the cooker included
        $this->assertEquals(3, $this->getStage($meal, 'cooking_equipment'));
    }

    public function test_the_prep_equipment_multiplies_the_prep_quality(): void
    {
        $knife = $this->createTestEquipment($this->restaurant, 1, 'Knife', false);
        $knife->quality_multiplier = 0.25;
        $knife->save();
        $this->ownEquipment($this->restaurant, $knife, 1);
        $this->chef->prep_quality = 4;
        $this->chef->save();
        $this->assign($this->chef, 'prep');

        $meal = $this->createTestMeal($this->restaurant, $this->stew);
        $meal->equipment = [['equipment_uuid' => $knife->uuid, 'amount' => 1, 'stage' => EquipmentStage::PREP->value, 'container' => false]];
        $meal->save();
        $this->callService('meal.prepare', [], ['meal_uuid' => $meal->uuid])->assertOk();
        $this->advance(10);

        $this->assertEquals(1, $this->getStage($meal, 'prep_multiplier'));
    }

    public function test_the_cooking_equipment_multiplies_the_quality_from_prep(): void
    {
        $this->stove->quality_multiplier = 0.5;
        $this->stove->save();
        $meal = $this->createTestMeal($this->restaurant, $this->stew, Meal::STATUS_PREPPED);
        $meal->prep_quality = 2;
        $meal->prep_equipment_bonus = 3;
        $meal->prep_multiplier = 1;
        $meal->save();

        $this->callService('meal.cook', ['cooker_uuid' => $this->stove->uuid, 'slot' => 1], ['meal_uuid' => $meal->uuid])->assertOk();
        $this->finishMoves($this->restaurant);

        $this->assertEquals(3, $this->getStage($meal, 'cooking_multiplier'));
    }

    public function test_what_a_multiplier_adds_is_true_quality(): void
    {
        $this->stew->difficulty = 10;
        $this->stew->save();
        $this->hireCook('Remy', 0);
        $meal = $this->cookStew();
        $this->advance(20);
        $this->roll($meal, 8);
        $this->assertTrue($meal->fresh()->isSubstandard());

        $meal = $meal->fresh();
        $meal->cooking_multiplier = 2;
        $meal->save();
        $this->assertFalse($meal->fresh()->isSubstandard());
    }

    public function test_the_serving_equipment_multiplies_the_quality_served(): void
    {
        $bowl = $this->createTestEquipment($this->restaurant, 1, 'Bowl', false);
        $bowl->quality_multiplier = 0.2;
        $bowl->quality_bonus = 1;
        $bowl->save();
        $this->ownEquipment($this->restaurant, $bowl, 1);
        $this->hireCook('Remy', 0);
        $meal = $this->cookStew();
        $meal->equipment = [['equipment_uuid' => $bowl->uuid, 'amount' => 1, 'stage' => EquipmentStage::SERVING->value, 'container' => false]];
        $meal->save();
        $this->advance(20);
        $this->roll($meal, 10);

        $this->callService('meal.plate', [], ['meal_uuid' => $meal->uuid])->assertOk();

        // The multiplier works on the quality of 10 the meal is served at, before the bowl's own bonus
        $plate = ServedMeal::where('recipe_uuid', $this->stew->uuid)->first();
        $this->assertEquals(2, $plate->quality_stages['serving_multiplier']);
        $this->assertEquals(13, $plate->quality);
    }

    public function test_the_equipment_fields_are_saved(): void
    {
        $response = $this->withHeaders(['Accept' => 'application/json'])->actingAs($this->getAdminUser())
            ->postJson(route('api.dnd.restaurant.inventory.equipment.create', ['restaurant_uuid' => $this->restaurant->uuid]), [
                'name' => 'Pot', 'category' => 'cookware', 'cleaning_time' => 5, 'size' => 1,
                'quality_bonus' => 3,
            ]);

        $response->assertCreated();
        $this->assertEquals(3, Equipment::where('name', 'Pot')->first()->quality_bonus);
    }
}

