<?php

namespace Tests\Feature\Api\DnD\Restaurant\ServiceApi;

use App\Enum\DnD\Restaurant\WorkStation;
use App\Models\DnD\Restaurant\Customer;
use App\Models\DnD\Restaurant\Order;
use App\Models\DnD\Restaurant\OrderItem;
use App\Models\DnD\Restaurant\Recipe;
use App\Models\DnD\Restaurant\Restaurant;
use App\Models\DnD\Restaurant\ServedMeal;
use App\Models\DnD\Restaurant\Table;
use App\Models\DnD\Restaurant\Work;
use App\Service\DnD\Restaurant\OrderService;
use App\Service\DnD\Restaurant\ShiftService;
use Tests\Feature\AbstractFeatureTester;
use Tests\Traits\DnD\RestaurantTestHelper;

/**
 * Covers customers eating the portions served to them by themselves. Every customer eats their portions one after
 * another, each for the consume time of its recipe divided by their eating speed. Drinks are drunk along with the rest
 */
class ConsumptionTest extends AbstractFeatureTester
{
    use RestaurantTestHelper;

    private Restaurant $restaurant;
    private Table $table;
    private Customer $bilbo;
    private Customer $frodo;
    private Order $order;

    public function setUp(): void
    {
        parent::setUp();
        $this->restaurant = $this->createTestRestaurant($this->getAdminUser());
        app(ShiftService::class)->startService($this->restaurant, '12:00');
        $this->restaurant->refresh();

        $this->table = $this->createTestTable($this->restaurant, null, 4, 'Booth');
        $this->bilbo = $this->createTestCustomer($this->restaurant, $this->table, 'Bilbo', 1);
        $this->frodo = $this->createTestCustomer($this->restaurant, $this->table, 'Frodo', 2);

        $this->order = new Order();
        $this->order->restaurant_uuid = $this->restaurant->uuid;
        $this->order->table_uuid = $this->table->uuid;
        $this->order->status = Order::STATUS_FULFILLED;
        $this->order->ordered_at = $this->restaurant->getNow();
        $this->order->save();
    }

    private function advance(int $minutes): void
    {
        $this->withHeaders(['Accept' => 'application/json'])->actingAs($this->getAdminUser())
            ->postJson(route('api.dnd.restaurant.service.time', ['restaurant_uuid' => $this->restaurant->uuid]), ['advance' => $minutes])
            ->assertOk();
    }

    /** Serves a portion of a new recipe to a customer, or the table as a whole, right now */
    private function serve(?Customer $customer, string $name, int $consumeTime = 10, string $type = 'meal'): OrderItem
    {
        $recipe = $this->createTestRecipe($this->restaurant, $name);
        $recipe->type = $type;
        $recipe->consume_time = $consumeTime;
        $recipe->save();

        $item = new OrderItem();
        $item->order_uuid = $this->order->uuid;
        $item->recipe_uuid = $recipe->uuid;
        $item->customer_uuid = $customer?->uuid;
        $item->name = $name;
        $item->price = 5;
        $item->served_at = $this->restaurant->fresh()->getNow();
        $item->save();

        return $item;
    }

    public function test_recipes_take_10_minutes_to_eat_by_default(): void
    {
        $recipe = new Recipe();
        $recipe->restaurant_uuid = $this->restaurant->uuid;
        $recipe->name = 'Plain';
        $recipe->type = 'meal';
        $recipe->price = 1;
        $recipe->save();

        $this->assertEquals(10, $recipe->fresh()->consume_time);
        $this->assertEquals(1, $this->bilbo->fresh()->eating_speed);
    }

    public function test_a_portion_is_eaten_once_its_consume_time_has_passed(): void
    {
        $item = $this->serve($this->bilbo, 'Stew');

        $this->advance(9);
        $this->assertNull($item->fresh()->consumed_at);
        $this->assertEquals(9, $item->fresh()->consume_progress);

        $this->advance(1);
        $this->assertEquals('12:10', $item->fresh()->consumed_at->format('H:i'));
    }

    public function test_the_eating_speed_shortens_the_time(): void
    {
        $this->bilbo->eating_speed = 2;
        $this->bilbo->save();
        $item = $this->serve($this->bilbo, 'Stew');

        $this->advance(5);

        $this->assertEquals('12:05', $item->fresh()->consumed_at->format('H:i'));
    }

    public function test_portions_are_eaten_one_after_another(): void
    {
        $stew = $this->serve($this->bilbo, 'Stew', 10);
        $pie = $this->serve($this->bilbo, 'Pie', 10);

        $this->advance(10);
        $this->assertNotNull($stew->fresh()->consumed_at);
        $this->assertEquals(0, $pie->fresh()->consume_progress);

        $this->advance(10);
        $this->assertEquals('12:20', $pie->fresh()->consumed_at->format('H:i'));
    }

    public function test_two_portions_of_the_same_recipe_are_both_eaten(): void
    {
        $first = $this->serve($this->bilbo, 'Stew', 10);
        $second = new OrderItem();
        $second->order_uuid = $this->order->uuid;
        $second->recipe_uuid = $first->recipe_uuid;
        $second->customer_uuid = $this->bilbo->uuid;
        $second->name = 'Stew';
        $second->price = 5;
        $second->served_at = $first->served_at;
        $second->save();

        $this->advance(10);
        $this->assertNotNull($first->fresh()->consumed_at);
        $this->assertEquals(0, $second->fresh()->consume_progress);

        $this->advance(10);
        $this->assertNotNull($second->fresh()->consumed_at);
    }

    public function test_time_left_over_from_a_portion_goes_to_the_next(): void
    {
        $stew = $this->serve($this->bilbo, 'Stew', 10);
        $pie = $this->serve($this->bilbo, 'Pie', 10);

        $this->advance(15);

        $this->assertNotNull($stew->fresh()->consumed_at);
        $this->assertEquals(5, $pie->fresh()->consume_progress);
    }

    public function test_customers_eat_at_the_same_time_as_each_other(): void
    {
        $bilbo = $this->serve($this->bilbo, 'Stew');
        $frodo = $this->serve($this->frodo, 'Pie');

        $this->advance(10);

        $this->assertNotNull($bilbo->fresh()->consumed_at);
        $this->assertNotNull($frodo->fresh()->consumed_at);
    }

    public function test_drinks_are_drunk_along_with_the_meals(): void
    {
        $stew = $this->serve($this->bilbo, 'Stew', 10);
        $pie = $this->serve($this->bilbo, 'Pie', 10);
        $ale = $this->serve($this->bilbo, 'Ale', 15, 'drink');

        $this->advance(15);
        $this->assertEquals('12:15', $ale->fresh()->consumed_at->format('H:i'));
        $this->assertEquals(5, $pie->fresh()->consume_progress);

        $this->advance(5);
        $this->assertEquals('12:20', $pie->fresh()->consumed_at->format('H:i'));
        $this->assertNotNull($stew->fresh()->consumed_at);
    }

    public function test_a_drink_that_takes_longer_than_the_meals_is_drunk_on_its_own(): void
    {
        $stew = $this->serve($this->bilbo, 'Stew', 10);
        $ale = $this->serve($this->bilbo, 'Ale', 30, 'drink');

        $this->advance(20);
        $this->assertNotNull($stew->fresh()->consumed_at);
        $this->assertNull($ale->fresh()->consumed_at);

        $this->advance(10);
        $this->assertEquals('12:30', $ale->fresh()->consumed_at->format('H:i'));
    }

    public function test_portions_for_the_table_are_left_to_be_eaten_by_hand(): void
    {
        $item = $this->serve(null, 'Bread');

        $this->advance(60);

        $this->assertNull($item->fresh()->consumed_at);
    }

    public function test_the_state_gives_how_much_was_eaten(): void
    {
        $this->serve($this->bilbo, 'Stew', 10);
        $this->advance(5);

        $response = $this->withHeaders(['Accept' => 'application/json'])->actingAs($this->getAdminUser())
            ->get(route('api.dnd.restaurant.service.get', ['restaurant_uuid' => $this->restaurant->uuid]));

        $this->assertEquals(0.5, $response->json('data.orders.0.items.0.eaten'));
    }

    public function test_the_eating_speed_is_set_on_a_customer(): void
    {
        $response = $this->withHeaders(['Accept' => 'application/json'])->actingAs($this->getAdminUser())
            ->postJson(route('api.dnd.restaurant.floor.customer.edit', ['restaurant_uuid' => $this->restaurant->uuid, 'customer_uuid' => $this->bilbo->uuid]), ['eating_speed' => 1.5]);

        $response->assertOk();
        $this->assertEquals(1.5, $this->bilbo->fresh()->eating_speed);
    }

    /** Puts a plate for an item on the table */
    private function plate(OrderItem $item): ServedMeal
    {
        $plate = new ServedMeal();
        $plate->restaurant_uuid = $this->restaurant->uuid;
        $plate->recipe_uuid = $item->recipe_uuid;
        $plate->order_item_uuid = $item->uuid;
        $plate->plated_at = now();
        $plate->save();

        return $plate;
    }

    public function test_the_order_is_eaten_once_every_portion_is(): void
    {
        $stew = $this->serve($this->bilbo, 'Stew');
        $pie = $this->serve($this->frodo, 'Pie', 20);

        $this->advance(10);
        $this->assertNull($this->order->fresh()->eaten_at);

        $this->advance(10);
        $this->assertEquals('12:20', $this->order->fresh()->eaten_at->format('H:i'));
    }

    public function test_the_waiter_clears_the_plates_in_trips_of_twice_the_capacity(): void
    {
        $waiter = $this->assignTestWaiter($this->table);
        $waiter->capacity = 1;
        $waiter->save();
        $plates = [];
        foreach (['Stew', 'Pie', 'Soup'] as $name) {
            $plates[] = $this->plate($this->serve($this->bilbo, $name, 1));
        }

        $this->advance(3);
        $this->assertEquals(3, ServedMeal::where('restaurant_uuid', $this->restaurant->uuid)->count());
        $this->assertEquals(2, Work::where('clearing', true)->where('restaurant_uuid', $this->restaurant->uuid)->whereNull('carrier_uuid')->count());

        $this->advance(OrderService::DELIVERY_MINUTES);
        $this->assertEquals(1, ServedMeal::where('restaurant_uuid', $this->restaurant->uuid)->count());

        $this->advance(OrderService::DELIVERY_MINUTES);
        $this->assertEquals(0, ServedMeal::where('restaurant_uuid', $this->restaurant->uuid)->count());
    }

    public function test_helpers_take_away_the_plates_that_do_not_fit_on_the_trip_of_the_waiter(): void
    {
        $waiter = $this->assignTestWaiter($this->table);
        $waiter->capacity = 1;
        $waiter->save();
        $helper = $this->createTestEmployee($this->restaurant, WorkStation::SERVING, 'Pippin');
        $helper->capacity = 1;
        $helper->save();
        foreach (['Stew', 'Pie', 'Soup'] as $name) {
            $this->plate($this->serve($this->bilbo, $name, 1));
        }

        $this->advance(3);
        $this->advance(OrderService::DELIVERY_MINUTES);

        $this->assertEquals(0, ServedMeal::where('restaurant_uuid', $this->restaurant->uuid)->count());
    }

    public function test_plates_are_cleared_at_once_without_a_waiter(): void
    {
        $this->plate($this->serve($this->bilbo, 'Stew', 1));

        $this->advance(1);

        $this->assertEquals(0, ServedMeal::where('restaurant_uuid', $this->restaurant->uuid)->count());
    }

    public function test_the_waiter_takes_the_plates_away_after_the_bill_is_settled(): void
    {
        $this->assignTestWaiter($this->table);
        $this->plate($this->serve($this->bilbo, 'Stew', 30));

        app(OrderService::class)->finishOrder($this->restaurant->fresh(), $this->order);

        $this->assertEquals(1, ServedMeal::where('restaurant_uuid', $this->restaurant->uuid)->count());
        $this->assertEquals(1, Work::where('clearing', true)->where('restaurant_uuid', $this->restaurant->uuid)->count());

        $this->advance(OrderService::DELIVERY_MINUTES);
        $this->assertEquals(0, ServedMeal::where('restaurant_uuid', $this->restaurant->uuid)->count());
    }

    public function test_ending_the_service_clears_the_plates_still_on_the_tables(): void
    {
        $this->assignTestWaiter($this->table);
        $this->plate($this->serve($this->bilbo, 'Stew', 30));

        app(ShiftService::class)->endService($this->restaurant->fresh());

        $this->assertEquals(0, ServedMeal::where('restaurant_uuid', $this->restaurant->uuid)->count());
    }

    public function test_the_state_tells_when_the_order_is_eaten(): void
    {
        $this->serve($this->bilbo, 'Stew', 1);
        $this->advance(1);

        $response = $this->withHeaders(['Accept' => 'application/json'])->actingAs($this->getAdminUser())
            ->get(route('api.dnd.restaurant.service.get', ['restaurant_uuid' => $this->restaurant->uuid]));

        $this->assertTrue($response->json('data.orders.0.eaten'));
    }
}
