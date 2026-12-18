<?php

namespace Tests\Feature\Api\DnD\Restaurant\FloorApi;

use App\Models\Auth\User;
use App\Models\DnD\Restaurant\Customer;
use App\Models\DnD\Restaurant\Event;
use App\Models\DnD\Restaurant\Order;
use App\Models\DnD\Restaurant\OrderItem;
use App\Models\DnD\Restaurant\Restaurant;
use App\Models\DnD\Restaurant\RestaurantUser;
use App\Models\DnD\Restaurant\Table;
use App\Service\DnD\Restaurant\SatisfactionService;
use App\Service\DnD\Restaurant\ShiftService;
use Illuminate\Testing\TestResponse;
use Tests\Feature\AbstractFeatureTester;
use Tests\Traits\DnD\RestaurantTestHelper;

/**
 * Covers players dismissing seated customers. They leave at once, and rate what they were served 5 satisfaction lower
 * than they otherwise would have
 */
class DismissCustomersTest extends AbstractFeatureTester
{
    use RestaurantTestHelper;

    private Restaurant $restaurant;
    private User $player;
    private Table $table;
    private Customer $bilbo;
    private Customer $frodo;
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
        $this->frodo = $this->createTestCustomer($this->restaurant, $this->table, 'Frodo', 2);

        $this->order = new Order();
        $this->order->restaurant_uuid = $this->restaurant->uuid;
        $this->order->table_uuid = $this->table->uuid;
        $this->order->service_uuid = $this->restaurant->getCurrentService()?->uuid;
        $this->order->status = Order::STATUS_FULFILLED;
        $this->order->ordered_at = $this->restaurant->getNow();
        $this->order->save();
    }

    /** Gives a customer a portion of stew that was served and rated 4 as a meal */
    private function serve(Customer $customer): OrderItem
    {
        $item = new OrderItem();
        $item->order_uuid = $this->order->uuid;
        $item->customer_uuid = $customer->uuid;
        $item->name = 'Stew';
        $item->price = 5;
        $item->served_at = $this->restaurant->getNow();
        $item->meal_satisfaction = 4;
        $item->save();

        return $item;
    }

    private function dismiss(array $customers, ?User $user = null): TestResponse
    {
        return $this->withHeaders(['Accept' => 'application/json'])->actingAs($user ?? $this->player)
            ->postJson(route('api.dnd.restaurant.floor.customer.dismiss', ['restaurant_uuid' => $this->restaurant->uuid]),
                ['uuids' => array_map(fn (Customer $customer) => $customer->uuid, $customers)]);
    }

    public function test_dismissed_customers_leave_and_rate_five_satisfaction_lower(): void
    {
        $item = $this->serve($this->bilbo);
        $rating = app(SatisfactionService::class);
        $expected = round($rating->combine(4, $rating->getServiceQuality($this->order, $this->restaurant->getNow())) - 5, 2);

        $response = $this->dismiss([$this->bilbo])->assertOk();

        $this->assertEquals('Customers dismissed', $response->json('message'));
        $this->assertNull($this->bilbo->fresh()->table_uuid);
        $this->assertEquals($expected, $item->fresh()->satisfaction);
    }

    public function test_the_rest_of_the_group_stays_seated_and_is_rated_as_usual(): void
    {
        $dismissed = $this->serve($this->bilbo);
        $staying = $this->serve($this->frodo);

        $this->dismiss([$this->bilbo])->assertOk();

        $this->assertNotNull($this->frodo->fresh()->table_uuid);
        $this->assertEquals(Order::STATUS_FULFILLED, $this->order->fresh()->status);
        $this->assertNull($staying->fresh()->satisfaction);

        // Once the last one leaves, the order is finished without rating the dismissed portion again
        $rated = $dismissed->fresh()->satisfaction;
        $this->dismiss([$this->frodo])->assertOk();
        $this->assertEquals(Order::STATUS_FINISHED, $this->order->fresh()->status);
        $this->assertEquals($rated, $dismissed->fresh()->satisfaction);
    }

    public function test_dismissing_a_whole_group_finishes_its_order_without_paying_for_what_never_came(): void
    {
        $this->serve($this->bilbo);
        $unserved = $this->serve($this->frodo);
        $unserved->served_at = null;
        $unserved->meal_satisfaction = null;
        $unserved->save();

        $this->dismiss([$this->bilbo, $this->frodo])->assertOk();

        $this->assertEquals(Order::STATUS_FINISHED, $this->order->fresh()->status);
        $this->assertEquals(0.0, $unserved->fresh()->price);
        $this->assertNull($unserved->fresh()->satisfaction);
    }

    public function test_customers_who_are_not_seated_cannot_be_dismissed(): void
    {
        $this->frodo->table_uuid = null;
        $this->frodo->seat = null;
        $this->frodo->save();

        $this->dismiss([$this->bilbo, $this->frodo])->assertBadRequest();

        $this->assertNotNull($this->bilbo->fresh()->table_uuid);
    }

    public function test_managers_can_dismiss_too(): void
    {
        $this->dismiss([$this->bilbo], $this->getAdminUser())->assertOk();

        $this->assertNull($this->bilbo->fresh()->table_uuid);
    }

    public function test_dismissed_portions_are_marked_and_the_dismissal_is_logged(): void
    {
        $dismissed = $this->serve($this->bilbo);
        $staying = $this->serve($this->frodo);

        $this->dismiss([$this->bilbo])->assertOk();

        $this->assertTrue($dismissed->fresh()->dismissed);
        $this->assertFalse($staying->fresh()->dismissed);
        $event = Event::where('restaurant_uuid', $this->restaurant->uuid)->where('subject_uuid', $this->bilbo->uuid)->first();
        $this->assertEquals('{customer} was dismissed and left unhappy', $event->label);
        $this->assertEquals(Event::SUBJECT_CUSTOMER, $event->subject_type);
    }

    public function test_someone_must_be_picked(): void
    {
        $this->dismiss([])->assertBadRequest();
    }
}
