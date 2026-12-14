<?php

namespace Tests\Feature\Api\DnD\Restaurant\ServiceApi;

use App\Enum\DnD\Restaurant\WorkStation;
use App\Models\DnD\Restaurant\Cooker;
use App\Models\DnD\Restaurant\Meal;
use App\Models\DnD\Restaurant\Order;
use App\Models\DnD\Restaurant\OrderItem;
use App\Models\DnD\Restaurant\Recipe;
use App\Models\DnD\Restaurant\Restaurant;
use App\Models\DnD\Restaurant\ServedMeal;
use App\Service\DnD\Restaurant\ConsumptionService;
use Illuminate\Testing\TestResponse;
use Tests\Feature\AbstractFeatureTester;
use Tests\Traits\DnD\RestaurantTestHelper;

/**
 * Covers the events the clock can be skipped to. The test recipe takes 20 minutes to cook
 */
class SkipEventsTest extends AbstractFeatureTester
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
        $this->stove = $this->createTestCooker($this->restaurant, 2);
        $this->createTestEmployee($this->restaurant, WorkStation::COOKING, 'Chef');
    }

    private function getService(): TestResponse
    {
        return $this->withHeaders(['Accept' => 'application/json'])
            ->actingAs($this->getAdminUser())
            ->get(route('api.dnd.restaurant.service.get', ['restaurant_uuid' => $this->restaurant->uuid]));
    }

    public function test_nothing_is_listed_when_nothing_is_about_to_happen(): void
    {
        $response = $this->getService();

        $response->assertOk();
        $this->assertSame([], $response->json('data.events'));
    }

    public function test_a_cooking_meal_is_listed_when_it_finishes(): void
    {
        $meal = $this->createTestMeal($this->restaurant, $this->recipe, Meal::STATUS_PREPPED);
        $this->withHeaders(['Accept' => 'application/json'])->actingAs($this->getAdminUser())
            ->post(route('api.dnd.restaurant.service.meal.cook', [
                'restaurant_uuid' => $this->restaurant->uuid,
                'meal_uuid' => $meal->uuid,
            ]), ['cooker_uuid' => $this->stove->uuid, 'slot' => 1])->assertOk();
        $this->finishMoves($this->restaurant);

        $events = $this->getService()->json('data.events');

        $this->assertCount(1, $events);
        $this->assertEquals('Stew finishes cooking', $events[0]['label']);
        $this->assertEquals('08:20', $events[0]['at']);
        $this->assertEquals(20, $events[0]['minutes']);
    }

    public function test_a_customer_finishing_their_meal_is_listed(): void
    {
        $table = $this->createTestTable($this->restaurant);
        $customer = $this->createTestCustomer($this->restaurant, $table, 'Bilbo');
        $customer->eating_speed = 2;
        $customer->save();
        $this->recipe->consume_time = 20;
        $this->recipe->save();
        $now = $this->restaurant->fresh()->getNow();

        $order = new Order();
        $order->restaurant_uuid = $this->restaurant->uuid;
        $order->table_uuid = $table->uuid;
        $order->status = Order::STATUS_FULFILLED;
        $order->ordered_at = $now;
        $order->save();

        $item = new OrderItem();
        $item->order_uuid = $order->uuid;
        $item->customer_uuid = $customer->uuid;
        $item->recipe_uuid = $this->recipe->uuid;
        $item->name = 'Stew';
        $item->price = 5;
        $item->served_at = $now;
        $item->save();

        $events = $this->getService()->json('data.events');

        $this->assertCount(1, $events);
        $this->assertEquals('Bilbo finishes eating', $events[0]['label']);
        $this->assertEquals(10, $events[0]['minutes']);
    }

    public function test_taking_an_order_and_taking_plates_away_are_listed(): void
    {
        $table = $this->createTestTable($this->restaurant, null, 4, 'Booth');
        $this->assignTestWaiter($table);
        $customer = $this->createTestCustomer($this->restaurant, $table, 'Bilbo');
        $now = $this->restaurant->fresh()->getNow();

        $order = new Order();
        $order->restaurant_uuid = $this->restaurant->uuid;
        $order->table_uuid = $table->uuid;
        $order->status = Order::STATUS_FULFILLED;
        $order->ordered_at = $now;
        $order->save();

        $item = new OrderItem();
        $item->order_uuid = $order->uuid;
        $item->customer_uuid = $customer->uuid;
        $item->recipe_uuid = $this->recipe->uuid;
        $item->name = 'Stew';
        $item->price = 5;
        $item->served_at = $now;
        $item->consumed_at = $now;
        $item->save();

        $plate = new ServedMeal();
        $plate->restaurant_uuid = $this->restaurant->uuid;
        $plate->recipe_uuid = $this->recipe->uuid;
        $plate->order_item_uuid = $item->uuid;
        $plate->plated_at = now();
        $plate->save();
        app(ConsumptionService::class)->takeAway($this->restaurant->fresh(), $order);

        $labels = array_column($this->getService()->json('data.events'), 'label');

        $this->assertEquals(['Stew taken away from Booth'], $labels);
    }
}
