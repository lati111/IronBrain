<?php

namespace Tests\Feature\Api\DnD\Restaurant\FloorApi;

use App\Models\Auth\User;
use App\Models\DnD\Restaurant\Customer;
use App\Models\DnD\Restaurant\Guest;
use App\Models\DnD\Restaurant\Order;
use App\Models\DnD\Restaurant\OrderItem;
use App\Models\DnD\Restaurant\Restaurant;
use App\Models\DnD\Restaurant\RestaurantUser;
use App\Models\DnD\Restaurant\Table;
use App\Service\DnD\Restaurant\ShiftService;
use Illuminate\Testing\TestResponse;
use Tests\Feature\AbstractFeatureTester;
use Tests\Traits\DnD\RestaurantTestHelper;

/**
 * Covers what a recurring customer remembers of the restaurant: how often they visited, what their portions were rated
 * on average, what they tipped and how often they were dismissed. Temporary customers have no history
 */
class CustomerHistoryTest extends AbstractFeatureTester
{
    use RestaurantTestHelper;

    private Restaurant $restaurant;
    private User $player;
    private Table $table;
    private Customer $bilbo;
    private Order $order;

    public function setUp(): void
    {
        parent::setUp();
        $this->restaurant = $this->createTestRestaurant($this->getAdminUser());
        $this->player = $this->getRandomUser(['dnd_restaurant.access']);
        $this->grantRestaurantAccess($this->restaurant, $this->player, RestaurantUser::ROLE_PLAYER);
        app(ShiftService::class)->startService($this->restaurant, '12:00');
        $this->restaurant->refresh();

        $this->table = $this->createTestTable($this->restaurant, null, 4, 'Booth');
        $this->bilbo = $this->createTestCustomer($this->restaurant, $this->table, 'Bilbo', 1);
        $this->bilbo->tip_expectation = 3;
        $this->bilbo->tip_rate = 10;
        $this->bilbo->tip_cap = 100;
        $this->bilbo->save();

        $this->order = new Order();
        $this->order->restaurant_uuid = $this->restaurant->uuid;
        $this->order->table_uuid = $this->table->uuid;
        $this->order->service_uuid = $this->restaurant->getCurrentService()?->uuid;
        $this->order->status = Order::STATUS_FULFILLED;
        $this->order->ordered_at = $this->restaurant->getNow();
        $this->order->save();
    }

    /** Gives Bilbo a portion of stew that was served, liked as a meal at the given satisfaction */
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

    private function describe(?User $user = null): array
    {
        $floor = $this->withHeaders(['Accept' => 'application/json'])->actingAs($user ?? $this->player)
            ->getJson(route('api.dnd.restaurant.floor.get', ['restaurant_uuid' => $this->restaurant->uuid]))->assertOk();

        return collect($floor->json('data.customers'))->firstWhere('uuid', $this->bilbo->uuid);
    }

    public function test_new_customers_have_nothing_in_their_history(): void
    {
        $this->assertEquals(['visits' => 0, 'satisfaction' => null, 'tips' => 0, 'dismissals' => 0], $this->describe()['history']);
    }

    public function test_finishing_an_order_adds_ratings_and_tips_to_the_history(): void
    {
        $this->serve(5);
        $this->serve(3);
        $this->postTo('api.dnd.restaurant.service.order.finish', ['order_uuid' => $this->order->uuid])->assertOk();

        $history = $this->describe()['history'];
        $ratings = OrderItem::where('order_uuid', $this->order->uuid)->pluck('satisfaction');

        $this->assertEquals(round($ratings->avg(), 1), $history['satisfaction']);
        $this->assertGreaterThan(0, $history['tips']);
        $this->assertEquals($this->order->fresh()->tip, ceil($history['tips']));
    }

    public function test_a_visit_is_counted_when_the_customer_leaves(): void
    {
        $this->serve(4);
        $this->postTo('api.dnd.restaurant.floor.customer.dismiss', [], ['uuids' => [$this->bilbo->uuid]])->assertOk();

        $this->assertEquals(1, $this->bilbo->fresh()->visits);
    }

    public function test_dismissals_are_counted_and_their_ratings_are_part_of_the_average(): void
    {
        $item = $this->serve(4);
        $this->postTo('api.dnd.restaurant.floor.customer.dismiss', [], ['uuids' => [$this->bilbo->uuid]])->assertOk();

        $bilbo = $this->bilbo->fresh();
        $this->assertEquals(1, $bilbo->dismissals);
        $this->assertEquals(1, $bilbo->ratings);
        $this->assertEquals($item->fresh()->satisfaction, $bilbo->satisfaction_total);
    }

    public function test_a_dismissed_portion_is_not_counted_again_when_the_order_finishes(): void
    {
        $this->serve(4);
        $this->postTo('api.dnd.restaurant.floor.customer.dismiss', [], ['uuids' => [$this->bilbo->uuid]])->assertOk();

        $this->assertEquals(Order::STATUS_FINISHED, $this->order->fresh()->status);
        $this->assertEquals(1, $this->bilbo->fresh()->ratings);
    }

    public function test_players_see_the_history_too(): void
    {
        $this->bilbo->visits = 3;
        $this->bilbo->save();

        $this->assertEquals(3, $this->describe($this->player)['history']['visits']);
    }

    public function test_temporary_customers_have_no_history(): void
    {
        $guest = new Guest();
        $guest->restaurant_uuid = $this->restaurant->uuid;
        $guest->date = $this->restaurant->date;
        $guest->save();
        $this->bilbo->guest_uuid = $guest->uuid;
        $this->bilbo->save();

        $this->assertNull($this->describe()['history']);
    }
}
