<?php

namespace Tests\Feature\Api\DnD\Restaurant\ServiceApi;

use App\Enum\DnD\Restaurant\EquipmentStage;
use App\Enum\DnD\Restaurant\WorkStation;
use App\Models\DnD\Restaurant\Customer;
use App\Models\DnD\Restaurant\Equipment;
use App\Models\DnD\Restaurant\Event;
use App\Models\DnD\Restaurant\Meal;
use App\Models\DnD\Restaurant\Order;
use App\Models\DnD\Restaurant\Recipe;
use App\Models\DnD\Restaurant\Restaurant;
use App\Models\DnD\Restaurant\RestaurantUser;
use App\Models\DnD\Restaurant\ServedMeal;
use App\Models\DnD\Restaurant\Table;
use App\Models\Auth\User;
use App\Service\DnD\Restaurant\EventService;
use App\Service\DnD\Restaurant\OrderService;
use Illuminate\Testing\TestResponse;
use Tests\Feature\AbstractFeatureTester;
use Tests\Traits\DnD\RestaurantTestHelper;

/**
 * Covers the event log, which tells everyone who follows the service what happened. With one customer seated, the
 * waiter takes an order in 2 minutes
 */
class EventLogTest extends AbstractFeatureTester
{
    use RestaurantTestHelper;

    private Restaurant $restaurant;
    private Recipe $recipe;
    private Table $table;
    private Customer $bilbo;
    private Equipment $plate;
    private User $player;

    public function setUp(): void
    {
        parent::setUp();
        $this->restaurant = $this->createTestRestaurant($this->getAdminUser());
        $this->restaurant->current_time = '12:00';
        $this->restaurant->save();

        $this->player = $this->getRandomUser(['dnd_restaurant.access']);
        $this->grantRestaurantAccess($this->restaurant, $this->player, RestaurantUser::ROLE_PLAYER);

        $this->recipe = $this->createTestRecipe($this->restaurant, 'Stew');
        $this->table = $this->createTestTable($this->restaurant, null, 4, 'Booth');
        $this->bilbo = $this->createTestCustomer($this->restaurant, $this->table, 'Bilbo', 1);
        $this->assignTestWaiter($this->table);

        $this->plate = $this->createTestEquipment($this->restaurant, 1, 'Plate', false);
        $this->ownEquipment($this->restaurant, $this->plate, 10);
        $this->addRecipeEquipment($this->recipe, $this->plate, 1, EquipmentStage::SERVING);
    }

    private function callService(string $route, array $parameters = [], array $routeParameters = []): TestResponse
    {
        return $this->withHeaders(['Accept' => 'application/json'])
            ->actingAs($this->getAdminUser())
            ->postJson(route('api.dnd.restaurant.service.' . $route, array_merge(['restaurant_uuid' => $this->restaurant->uuid], $routeParameters)), $parameters);
    }

    private function getAs(User $user, string $route, array $routeParameters = []): TestResponse
    {
        return $this->withHeaders(['Accept' => 'application/json'])
            ->actingAs($user)
            ->getJson(route('api.dnd.restaurant.service.' . $route, array_merge(['restaurant_uuid' => $this->restaurant->uuid], $routeParameters)));
    }

    private function getLog(?User $user = null): array
    {
        return $this->getAs($user ?? $this->getAdminUser(), 'get')->assertOk()->json('data.log');
    }

    private function getLabels(?User $user = null): array
    {
        return array_column($this->getLog($user), 'label');
    }

    private function advance(int $minutes): TestResponse
    {
        return $this->callService('time', ['advance' => $minutes])->assertOk();
    }

    /** Places an order for the table, and lets the waiter take it */
    private function placeOrder(): Order
    {
        $this->callService('order.place', [
            'table_uuid' => $this->table->uuid,
            'items' => [['recipe_uuid' => $this->recipe->uuid, 'customer_uuid' => null]],
        ])->assertCreated();
        $this->advance(OrderService::ORDER_MINUTES_PER_CUSTOMER * 2);

        return Order::where('table_uuid', $this->table->uuid)->first();
    }

    /** Places an order and has it brought to the table */
    private function placeServedOrder(): Order
    {
        $order = $this->placeOrder();
        $meal = $this->createTestMeal($this->restaurant, $this->recipe, Meal::STATUS_COOKING);
        $meal->portions_left = 1;
        $meal->cooking_ends_at = $this->restaurant->getNow()->subMinutes(5);
        $meal->expires_at = $this->restaurant->getNow()->addHours(6);
        $meal->cooking_settled = true;
        $meal->equipment = [['equipment_uuid' => $this->plate->uuid, 'amount' => 1, 'stage' => 'serving', 'container' => false]];
        $meal->save();

        $this->callService('meal.plate', [], ['meal_uuid' => $meal->uuid])->assertOk();
        $plate = ServedMeal::where('restaurant_uuid', $this->restaurant->uuid)->whereNull('order_item_uuid')->latest()->first();
        $this->callService('plate.deliver', ['table_uuid' => $this->table->uuid], ['plate_uuid' => $plate->uuid])->assertOk();
        $this->advance(OrderService::DELIVERY_MINUTES);

        return $order;
    }

    public function test_the_log_starts_empty(): void
    {
        $this->assertSame([], $this->getLog());
    }

    public function test_a_placed_and_taken_order_is_logged_with_the_order(): void
    {
        $order = $this->placeOrder();

        $log = collect($this->getLog());
        $this->assertContains('Order placed at Booth', $log->pluck('label'));
        $taken = $log->firstWhere('label', 'Order taken at Booth');
        $this->assertEquals(Event::SUBJECT_ORDER, $taken['subject_type']);
        $this->assertEquals($order->uuid, $taken['subject_uuid']);
        $this->assertFalse($taken['cleared']);
    }

    public function test_a_finished_meal_is_logged_when_its_cooking_ends(): void
    {
        $stove = $this->createTestCooker($this->restaurant);
        $this->createTestEmployee($this->restaurant, WorkStation::COOKING, 'Chef');
        $meal = $this->createTestMeal($this->restaurant, $this->recipe, Meal::STATUS_PREPPED);
        $this->callService('meal.cook', ['cooker_uuid' => $stove->uuid, 'slot' => 1], ['meal_uuid' => $meal->uuid])->assertOk();
        $this->finishMoves($this->restaurant);

        $this->advance(30);

        $entry = collect($this->getLog())->firstWhere('label', 'Stew finished cooking');
        $this->assertNotNull($entry);
        $this->assertEquals(Event::SUBJECT_MEAL, $entry['subject_type']);
        $this->assertEquals($meal->uuid, $entry['subject_uuid']);
        $this->assertEquals('12:20', $entry['time']);
    }

    public function test_a_settled_bill_is_logged_and_can_be_opened_again_by_a_player(): void
    {
        $order = $this->placeServedOrder();
        $this->callService('order.finish', [], ['order_uuid' => $order->uuid])->assertOk();

        $entry = collect($this->getLog($this->player))->firstWhere('label', 'Bill settled at Booth, earning 5b with 0b in tips');
        $this->assertEquals(Event::SUBJECT_BILL, $entry['subject_type']);
        $this->assertEquals($order->uuid, $entry['subject_uuid']);

        $response = $this->getAs($this->player, 'order.bill.show', ['order_uuid' => $order->uuid]);
        $response->assertOk();
        $this->assertNotNull($response->json('data.bill'));
    }

    public function test_a_bill_that_is_not_settled_cannot_be_opened(): void
    {
        $order = $this->placeOrder();

        $this->getAs($this->getAdminUser(), 'order.bill.show', ['order_uuid' => $order->uuid])->assertBadRequest();
    }

    public function test_players_see_every_event(): void
    {
        $this->placeOrder();

        $this->assertNotEmpty($this->getLabels());
        $this->assertEquals($this->getLabels(), $this->getLabels($this->player));
    }

    public function test_players_see_customers_that_are_not_revealed_by_their_hidden_name(): void
    {
        app(EventService::class)->log($this->restaurant, EventService::CUSTOMER_TAG . ' orders again', Event::SUBJECT_CUSTOMER, $this->bilbo->uuid);
        $shown = $this->bilbo->getShownName();
        $this->assertNotEmpty($shown);

        $this->assertContains($shown . ' orders again', $this->getLabels());
        $this->assertNotContains(EventService::CUSTOMER_TAG . ' orders again', $this->getLabels($this->player));
    }

    public function test_moving_the_clock_clears_the_notifications_but_keeps_the_log(): void
    {
        $this->placeOrder();
        $before = count($this->getLog());

        $this->advance(5);

        $log = $this->getLog();
        $this->assertGreaterThanOrEqual($before, count($log));
        $this->assertContains(true, array_column($log, 'cleared'));
        $this->assertSame(
            [],
            array_filter($log, fn (array $entry) => !$entry['cleared'] && $entry['label'] === 'Order placed at Booth')
        );
    }

    public function test_the_newest_events_come_first(): void
    {
        $service = app(EventService::class);
        $service->log($this->restaurant, 'First', at: $this->restaurant->getNow());
        $service->log($this->restaurant, 'Second', at: $this->restaurant->getNow()->addMinutes(5));

        $this->assertEquals(['Second', 'First'], $this->getLabels());
    }
}
