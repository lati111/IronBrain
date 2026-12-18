<?php

namespace Tests\Feature\Api\DnD\Restaurant\FloorApi;

use App\Models\DnD\Restaurant\Customer;
use App\Models\DnD\Restaurant\Order;
use App\Models\DnD\Restaurant\OrderItem;
use App\Models\DnD\Restaurant\Restaurant;
use App\Models\DnD\Restaurant\Table;
use App\Service\DnD\Restaurant\ReputationService;
use App\Service\DnD\Restaurant\ShiftService;
use Illuminate\Testing\TestResponse;
use Tests\Feature\AbstractFeatureTester;
use Tests\Traits\DnD\RestaurantTestHelper;

/**
 * Covers the reputation of a restaurant, which starts at 3 and moves a share of the way to every rating, and drops for
 * every customer that is dismissed. It stays between 1 and 5
 */
class ReputationTest extends AbstractFeatureTester
{
    use RestaurantTestHelper;

    private Restaurant $restaurant;
    private Table $table;
    private Customer $bilbo;
    private Order $order;

    public function setUp(): void
    {
        parent::setUp();
        $this->restaurant = $this->createTestRestaurant($this->getAdminUser());
        app(ShiftService::class)->startService($this->restaurant, '12:00');
        $this->restaurant->refresh();

        $this->table = $this->createTestTable($this->restaurant, null, 4, 'Booth');
        $this->bilbo = $this->createTestCustomer($this->restaurant, $this->table, 'Bilbo', 1);

        $this->order = new Order();
        $this->order->restaurant_uuid = $this->restaurant->uuid;
        $this->order->table_uuid = $this->table->uuid;
        $this->order->service_uuid = $this->restaurant->getCurrentService()?->uuid;
        $this->order->status = Order::STATUS_FULFILLED;
        $this->order->ordered_at = $this->restaurant->getNow();
        $this->order->save();
    }

    private function serve(float $meal): OrderItem
    {
        $item = new OrderItem();
        $item->order_uuid = $this->order->uuid;
        $item->customer_uuid = $this->bilbo->uuid;
        $item->name = 'Stew';
        $item->price = 5;
        $item->served_at = $this->restaurant->getNow();
        $item->meal_satisfaction = $meal;
        $item->save();

        return $item;
    }

    private function postTo(string $route, array $parameters = [], array $data = []): TestResponse
    {
        return $this->withHeaders(['Accept' => 'application/json'])->actingAs($this->getAdminUser())
            ->postJson(route($route, ['restaurant_uuid' => $this->restaurant->uuid] + $parameters), $data);
    }

    public function test_restaurants_start_in_the_middle(): void
    {
        $this->assertEquals(3.0, $this->restaurant->fresh()->reputation);
    }

    public function test_the_reputation_moves_towards_what_was_rated(): void
    {
        $this->serve(5);
        $this->postTo('api.dnd.restaurant.service.order.finish', ['order_uuid' => $this->order->uuid])->assertOk();

        $rating = OrderItem::where('order_uuid', $this->order->uuid)->first()->satisfaction;
        $this->assertEquals(round(3 + ($rating - 3) * ReputationService::RATING_WEIGHT, 2), $this->restaurant->fresh()->reputation);
    }

    public function test_dismissing_a_customer_lowers_it(): void
    {
        $this->postTo('api.dnd.restaurant.floor.customer.dismiss', [], ['uuids' => [$this->bilbo->uuid]])->assertOk();

        $this->assertEquals(round(3 - ReputationService::DISMISSED_PENALTY, 2), $this->restaurant->fresh()->reputation);
    }

    public function test_it_never_leaves_its_range(): void
    {
        $reputation = app(ReputationService::class);

        $this->restaurant->reputation = ReputationService::MIN;
        $reputation->dismiss($this->restaurant);
        $this->assertEquals(ReputationService::MIN, $this->restaurant->fresh()->reputation);

        $this->restaurant->reputation = ReputationService::MAX;
        $item = new OrderItem();
        $item->satisfaction = 5;
        $reputation->rate($this->restaurant, [$item]);
        $this->assertEquals(ReputationService::MAX, $this->restaurant->fresh()->reputation);
    }

    public function test_the_service_shows_the_reputation(): void
    {
        $state = $this->withHeaders(['Accept' => 'application/json'])->actingAs($this->getAdminUser())
            ->getJson(route('api.dnd.restaurant.service.get', ['restaurant_uuid' => $this->restaurant->uuid]))->assertOk();

        $this->assertEquals(3.0, $state->json('data.clock.reputation'));
    }
}
