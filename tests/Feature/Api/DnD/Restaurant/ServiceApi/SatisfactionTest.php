<?php

namespace Tests\Feature\Api\DnD\Restaurant\ServiceApi;

use App\Models\DnD\Restaurant\Customer;
use App\Models\DnD\Restaurant\Employee;
use App\Models\DnD\Restaurant\Meal;
use App\Models\DnD\Restaurant\Order;
use App\Models\DnD\Restaurant\OrderItem;
use App\Models\DnD\Restaurant\Recipe;
use App\Models\DnD\Restaurant\Restaurant;
use App\Models\DnD\Restaurant\ServedMeal;
use App\Models\DnD\Restaurant\Table;
use App\Models\DnD\Restaurant\Transaction;
use App\Service\DnD\Restaurant\OrderService;
use App\Service\DnD\Restaurant\SatisfactionService;
use App\Service\DnD\Restaurant\ShiftService;
use Illuminate\Testing\TestResponse;
use Tests\Feature\AbstractFeatureTester;
use Tests\Traits\DnD\RestaurantTestHelper;

/**
 * Covers how satisfied customers are, made up of how they liked their meal and how they liked the service. A meal is
 * liked a star for every 5 quality it is served at, two less when it had spoiled. The service quality adds a star for
 * every 2 points, and only counts once the order is finished. The recipe's difficulty is 10, so a portion rolled at 30
 * is served at 20. Taking the order of the two customers takes the waiter 4 minutes and bringing a plate 2
 */
class SatisfactionTest extends AbstractFeatureTester
{
    use RestaurantTestHelper;

    private Restaurant $restaurant;
    private Recipe $recipe;
    private Table $table;
    private Employee $waiter;
    private Customer $bilbo;
    private Customer $frodo;

    public function setUp(): void
    {
        parent::setUp();
        $this->restaurant = $this->createTestRestaurant($this->getAdminUser());
        app(ShiftService::class)->startService($this->restaurant, '12:00');
        $this->restaurant->refresh();

        $this->recipe = $this->createTestRecipe($this->restaurant, 'Stew');
        $this->recipe->difficulty = 10;
        $this->recipe->save();
        $this->table = $this->createTestTable($this->restaurant, null, 4, 'Booth');
        $this->bilbo = $this->createTestCustomer($this->restaurant, $this->table, 'Bilbo', 1);
        $this->frodo = $this->createTestCustomer($this->restaurant, $this->table, 'Frodo', 2);
        $this->waiter = $this->assignTestWaiter($this->table);
    }

    private function callService(string $route, array $parameters = [], array $routeParameters = []): TestResponse
    {
        return $this->withHeaders(['Accept' => 'application/json'])
            ->actingAs($this->getAdminUser())
            ->postJson(route('api.dnd.restaurant.service.' . $route, array_merge(['restaurant_uuid' => $this->restaurant->uuid], $routeParameters)), $parameters);
    }

    private function advance(int $minutes): void
    {
        $this->callService('time', ['advance' => $minutes])->assertOk();
    }

    private function getState(): TestResponse
    {
        return $this->withHeaders(['Accept' => 'application/json'])->actingAs($this->getAdminUser())
            ->get(route('api.dnd.restaurant.service.get', ['restaurant_uuid' => $this->restaurant->uuid]));
    }

    /** Places an order of a portion for each customer given, and lets the waiter take it */
    private function order(array $parameters = [], Customer ...$customers): Order
    {
        $items = array_map(fn (Customer $customer) => ['recipe_uuid' => $this->recipe->uuid, 'customer_uuid' => $customer->uuid], $customers);
        $this->callService('order.place', array_merge(['table_uuid' => $this->table->uuid, 'items' => $items], $parameters))->assertCreated();
        $this->advance(OrderService::ORDER_MINUTES_PER_CUSTOMER * 2);

        return Order::where('table_uuid', $this->table->uuid)->latest()->first();
    }

    /** Plates a portion of a freshly cooked meal that turned out at a quality */
    private function plate(?int $quality): ServedMeal
    {
        $meal = $this->createTestMeal($this->restaurant, $this->recipe, Meal::STATUS_COOKING);
        $meal->portions_left = 1;
        $meal->quality = $quality;
        $meal->cooking_ends_at = $this->restaurant->fresh()->getNow();
        $meal->expires_at = $this->restaurant->fresh()->getNow()->addHours(6);
        $meal->cooking_settled = true;
        $meal->equipment = [];
        $meal->save();

        $this->callService('meal.plate', [], ['meal_uuid' => $meal->uuid])->assertOk();
        return ServedMeal::where('restaurant_uuid', $this->restaurant->uuid)->whereNull('order_item_uuid')->latest()->first();
    }

    /** Lets the waiter bring a plate, returning the entry it served */
    private function deliver(ServedMeal $plate): OrderItem
    {
        $this->callService('plate.deliver', ['table_uuid' => $this->table->uuid], ['plate_uuid' => $plate->uuid])->assertOk();
        $this->advance(OrderService::DELIVERY_MINUTES);

        return OrderItem::find($plate->fresh()->order_item_uuid);
    }

    private function finish(Order $order): TestResponse
    {
        return $this->callService('order.finish', [], ['order_uuid' => $order->uuid])->assertOk();
    }

    private function getServiceStages(): array
    {
        return $this->getState()->json('data.orders.0.service_stages');
    }

    //| meals

    public function test_a_meal_is_liked_a_star_for_every_5_quality(): void
    {
        $this->order([], $this->bilbo, $this->frodo);

        $this->assertEquals(4, $this->deliver($this->plate(30))->meal_satisfaction);
        $this->assertEquals(0.4, $this->deliver($this->plate(12))->meal_satisfaction);
    }

    public function test_a_meal_is_liked_at_most_5_stars(): void
    {
        $this->order([], $this->bilbo);

        $this->assertEquals(5, $this->deliver($this->plate(100))->meal_satisfaction);
    }

    public function test_the_order_shows_the_meals_apart_from_the_service(): void
    {
        $this->order([], $this->bilbo, $this->frodo);
        $this->deliver($this->plate(30));
        $this->deliver($this->plate(12));

        $order = $this->getState()->json('data.orders.0');

        // Meals liked for 4 and 0.4 on average, while the service adds on top of that
        $this->assertEquals(2.2, $order['meal_satisfaction']);
        $this->assertArrayHasKey('service_satisfaction', $order);
    }

    public function test_old_portions_disappoint(): void
    {
        $this->order([], $this->bilbo);
        $plate = $this->plate(20);
        $plate->finished_at = $this->restaurant->fresh()->getNow()->subHours(6);
        $plate->save();

        // Liked for 2 stars at that quality, and one less for being old
        $this->assertEquals(1, $this->deliver($plate)->meal_satisfaction);
    }

    public function test_the_entry_keeps_the_quality_it_was_served_at(): void
    {
        $this->order([], $this->bilbo);

        $item = $this->deliver($this->plate(30));

        $this->assertEquals(20, $item->quality);
        $this->assertEquals(30, $item->quality_stages['roll']);
        $this->assertEquals(-10, $item->quality_stages['difficulty']);
    }

    //| rating

    public function test_customers_are_rated_once_the_order_is_finished(): void
    {
        $order = $this->order([], $this->bilbo);
        $item = $this->deliver($this->plate(30));
        $this->assertNull($item->satisfaction);

        $this->finish($order);

        // Served well within the wait offset, which adds 2 service quality
        $this->assertEquals(5, $item->fresh()->satisfaction);
    }

    public function test_the_service_is_combined_with_the_meal(): void
    {
        $order = $this->order([], $this->bilbo);
        $plate = $this->plate(20);
        $this->advance(20);
        $item = $this->deliver($plate);

        $this->finish($order);

        // Served 10 minutes past the wait offset, which costs 2 service quality and so a star
        $this->assertEquals(1, $item->fresh()->satisfaction);
    }

    public function test_the_rating_never_drops_below_1(): void
    {
        $order = $this->order([], $this->bilbo, $this->frodo);
        $plate = $this->plate(10);
        $this->advance(60);
        $low = $this->deliver($plate);
        $high = $this->deliver($this->plate(60));

        $this->finish($order);

        $this->assertEquals(1, $low->fresh()->satisfaction);
        $this->assertEquals(1, $high->fresh()->satisfaction);
    }

    public function test_each_meal_is_rated_by_how_it_was_liked_with_the_service(): void
    {
        $order = $this->order([], $this->bilbo, $this->frodo);
        $good = $this->deliver($this->plate(30));
        $bad = $this->deliver($this->plate(12));

        $this->finish($order);

        // Meals liked for 4 and 0.4, and the service adds a star to each
        $this->assertEquals([5, 1.4], [$good->fresh()->satisfaction, $bad->fresh()->satisfaction]);
    }

    //| service

    public function test_the_wait_at_the_entrance_moves_onto_the_order(): void
    {
        $this->bilbo->entrance_wait = 3;
        $this->bilbo->save();
        $this->frodo->entrance_wait = 1;
        $this->frodo->save();

        $order = $this->order([], $this->bilbo);

        $this->assertEquals(3, $order->entrance_wait);
        $this->assertEquals(0, $this->bilbo->fresh()->entrance_wait);
        $this->assertEquals(-3, $this->getServiceStages()['entrance']);
    }

    public function test_every_5_minutes_waiting_for_the_order_to_be_taken_costs_a_point(): void
    {
        $order = $this->order([], $this->bilbo);
        $order->order_wait = 14;
        $order->save();

        $this->assertEquals(-2, $this->getServiceStages()['ordering']);
    }

    public function test_the_waiter_adds_their_hospitality_for_the_time_they_waited(): void
    {
        $this->waiter->hospitality = 4;
        $this->waiter->save();
        $this->order([], $this->bilbo, $this->frodo);
        // Half of their hospitality counts
        $this->assertEquals(2, $this->getServiceStages()['waiter']);

        $other = $this->assignTestWaiter($this->table, 'Other');
        $other->hospitality = 2;
        $other->save();
        $this->advance(4);
        $this->assertEquals(1.5, $this->getServiceStages()['waiter']);

        // Nobody waited the table for the other half of the time
        $this->table->employee_uuid = null;
        $this->table->save();
        $this->advance(8);
        $this->assertEquals(0.75, $this->getServiceStages()['waiter']);
    }

    public function test_food_arriving_quickly_adds_to_the_service(): void
    {
        $this->order([], $this->bilbo, $this->frodo);
        $this->assertEquals(2, $this->getServiceStages()['serving']);

        // The time bringing the plate doesn't count, so this arrives 5 minutes in, which is no longer half the offset
        $plate = $this->plate(20);
        $this->advance(5);
        $this->deliver($plate);
        $this->deliver($this->plate(20));

        $this->assertEquals(1, $this->getServiceStages()['serving']);
    }

    public function test_every_5_minutes_past_the_wait_offset_costs_a_point(): void
    {
        $this->order([], $this->bilbo);
        $this->advance(24);

        $this->assertEquals(-2, $this->getServiceStages()['serving']);
    }

    public function test_the_wait_offset_can_be_set_when_ordering(): void
    {
        $order = $this->order(['wait_offset' => 30], $this->bilbo);
        $this->advance(24);

        $this->assertEquals(30, $order->wait_offset);
        $this->assertEquals(1, $this->getServiceStages()['serving']);
    }

    public function test_every_5_minutes_waiting_for_the_bill_costs_a_point(): void
    {
        $order = $this->order([], $this->bilbo);
        $this->callService('order.bill', [], ['order_uuid' => $order->uuid])->assertOk();
        $this->advance(10);

        $this->assertEquals(-2, $this->getServiceStages()['bill']);
        $this->callService('order.bill', [], ['order_uuid' => $order->uuid])->assertBadRequest();
    }

    public function test_waiting_another_table_costs_a_share_of_the_service(): void
    {
        $this->waiter->hospitality = 4;
        $this->waiter->waiting_capacity = 2;
        $this->waiter->save();
        $other = $this->createTestTable($this->restaurant, null, 4, 'Corner');
        $other->employee_uuid = $this->waiter->uuid;
        $other->save();
        $this->createTestCustomer($this->restaurant, $other, 'Sam');
        $this->callService('order.place', ['table_uuid' => $other->uuid, 'items' => []])->assertCreated();

        $this->order([], $this->bilbo);

        $stages = collect($this->getState()->json('data.orders'))->firstWhere('table_uuid', $this->table->uuid)['service_stages'];
        $this->assertEquals(-0.1 * abs(array_sum($stages) - $stages['workload']), $stages['workload']);
    }

    public function test_every_other_group_at_the_table_costs_a_point(): void
    {
        $this->frodo->table_group = 2;
        $this->frodo->save();
        $sam = $this->createTestCustomer($this->restaurant, $this->table, 'Sam', 3);
        $sam->table_group = 3;
        $sam->save();

        $this->order([], $this->bilbo);

        $this->assertEquals(-4, $this->getServiceStages()['crowding']);
    }

    public function test_a_table_with_a_single_group_is_not_crowded(): void
    {
        $this->order([], $this->bilbo, $this->frodo);

        $this->assertArrayNotHasKey('crowding', array_filter($this->getServiceStages()));
    }

    public function test_waiting_more_tables_than_the_capacity_costs_more(): void
    {
        $service = app(SatisfactionService::class);

        // 10% for each table beside this one, and 25% for each one past the capacity
        $this->assertEquals(0.1, $service->getWorkload(2, 3));
        $this->assertEquals(0.2, $service->getWorkload(3, 3));
        $this->assertEquals(0.35, $service->getWorkload(3, 2));
    }

    //| the bill

    public function test_finishing_shows_the_bill(): void
    {
        $order = $this->order([], $this->bilbo);
        $this->deliver($this->plate(30));

        $bill = $this->finish($order)->json('data.bill');

        $this->assertEquals('Booth', $bill['table_name']);
        $this->assertEquals(2, $bill['service_quality']);
        $this->assertEquals(1, $bill['service_satisfaction']);
        $this->assertEquals(5, $bill['satisfaction']);
        $this->assertEquals(['Stew', 'Bilbo', 20, 4, 5], [
            $bill['items'][0]['name'], $bill['items'][0]['customer_name'], $bill['items'][0]['quality'],
            $bill['items'][0]['meal_satisfaction'], $bill['items'][0]['satisfaction'],
        ]);
        $this->assertEquals($bill['food'] + $bill['tip'], $bill['payable']);
    }

    //| averages

    public function test_orders_and_customers_show_how_satisfied_they_were(): void
    {
        $order = $this->order([], $this->bilbo, $this->frodo);
        $this->deliver($this->plate(30));
        $this->deliver($this->plate(20));

        // Before the order is finished, the rating is what it would be with the service as it stands
        $state = $this->getState();
        $this->assertEquals(4, $state->json('data.orders.0.satisfaction'));
        $this->assertEqualsCanonicalizing([5, 3], array_column($state->json('data.orders.0.items'), 'satisfaction'));

        $this->finish($order);
        $this->callService('end')->assertOk();
        $transaction = Transaction::where('restaurant_uuid', $this->restaurant->uuid)->first();
        $details = $this->withHeaders(['Accept' => 'application/json'])->actingAs($this->getAdminUser())
            ->get(route('api.dnd.restaurant.finances.transaction', ['restaurant_uuid' => $this->restaurant->uuid, 'transaction_uuid' => $transaction->uuid]));

        $this->assertEquals(4, $details->json('data.service.satisfaction'));
        $this->assertEquals(4, $details->json('data.orders.0.satisfaction'));
        // Both portions were ordered at once, so either customer may have been served first
        $customers = collect($details->json('data.customers'));
        $this->assertEqualsCanonicalizing(['Bilbo', 'Frodo'], $customers->pluck('name')->all());
        $this->assertEqualsCanonicalizing([5, 3], $customers->pluck('satisfaction')->all());
    }

    public function test_nothing_is_rated_before_it_is_served(): void
    {
        $this->order([], $this->bilbo);

        $state = $this->getState();

        $this->assertNull($state->json('data.orders.0.satisfaction'));
        $this->assertNull($state->json('data.orders.0.items.0.satisfaction'));
    }
}
