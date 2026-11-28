<?php

namespace Tests\Feature\Api\DnD\Restaurant\GuestlistApi;

use App\Enum\DnD\Restaurant\KitchenPreference;
use App\Enum\DnD\Restaurant\SalesPreference;
use App\Models\DnD\Restaurant\Customer;
use App\Models\DnD\Restaurant\Guest;
use App\Models\DnD\Restaurant\GuestGroup;
use App\Models\DnD\Restaurant\Restaurant;
use Tests\Feature\AbstractFeatureTester;
use Tests\Traits\DnD\RestaurantTestHelper;

class AddGuestGroupTest extends AbstractFeatureTester
{
    use RestaurantTestHelper;

    private Restaurant $restaurant;
    private GuestGroup $group;
    private Customer $bilbo;

    public function setUp(): void
    {
        parent::setUp();
        $this->restaurant = $this->createTestRestaurant($this->getAdminUser());

        $this->group = new GuestGroup();
        $this->group->restaurant_uuid = $this->restaurant->uuid;
        $this->group->date = $this->restaurant->date;
        $this->group->save();

        $this->bilbo = $this->createTestCustomer($this->restaurant, null, 'Bilbo Baggins');

        $guest = new Guest();
        $guest->restaurant_uuid = $this->restaurant->uuid;
        $guest->group_uuid = $this->group->uuid;
        $guest->date = $this->restaurant->date;
        $guest->customer_uuid = $this->bilbo->uuid;
        $guest->budget = 25;
        $guest->kitchen_preference = KitchenPreference::ALWAYS;
        $guest->sales_preference = SalesPreference::GREATLY;
        $guest->auto_order = [['type' => 'dish', 'tags' => [], 'budget' => 10]];
        $guest->save();
    }

    private function getRoute(): string
    {
        return route('api.dnd.restaurant.floor.guestgroup.add', [
            'restaurant_uuid' => $this->restaurant->uuid,
            'group_uuid'      => $this->group->uuid,
        ]);
    }

    public function test_guests_arrive_at_the_entrance_with_their_order(): void
    {
        $response = $this->actingAs($this->getAdminUser())->withHeaders(['Accept' => 'application/json'])->post($this->getRoute());

        $response->assertOk();
        $customer = $this->bilbo->fresh();
        $this->assertNotNull($customer->entered_at);
        $this->assertEquals(25, $customer->budget);
        $this->assertEquals(KitchenPreference::ALWAYS, $customer->kitchen_preference);
        $this->assertEquals(SalesPreference::GREATLY, $customer->sales_preference);
        $this->assertEquals('dish', $customer->auto_order[0]['type']);
    }

    public function test_customer_arrives_as_themselves_not_as_a_copy(): void
    {
        $this->actingAs($this->getAdminUser())->withHeaders(['Accept' => 'application/json'])->post($this->getRoute())->assertOk();

        $this->assertEquals(1, Customer::where('restaurant_uuid', $this->restaurant->uuid)->count());
    }

    public function test_seated_customer_stays_seated(): void
    {
        $table = $this->createTestTable($this->restaurant);
        $this->bilbo->table_uuid = $table->uuid;
        $this->bilbo->seat = 1;
        $this->bilbo->save();

        $this->actingAs($this->getAdminUser())->withHeaders(['Accept' => 'application/json'])->post($this->getRoute())->assertOk();

        $customer = $this->bilbo->fresh();
        $this->assertEquals($table->uuid, $customer->table_uuid);
        $this->assertNull($customer->entered_at);
        $this->assertEquals(25, $customer->budget);
    }

    public function test_group_is_marked_as_arrived(): void
    {
        $response = $this->actingAs($this->getAdminUser())->withHeaders(['Accept' => 'application/json'])->post($this->getRoute());

        $this->assertNotNull($this->group->fresh()->added_at);
        $this->assertTrue($response->json('data.floor.guest_groups.0.added'));
    }

    public function test_group_of_another_restaurant_is_not_found(): void
    {
        $other = $this->createTestRestaurant($this->getRandomUser(), 'Someone else');

        $response = $this->actingAs($this->getAdminUser())->withHeaders(['Accept' => 'application/json'])->post(route('api.dnd.restaurant.floor.guestgroup.add', [
            'restaurant_uuid' => $other->uuid,
            'group_uuid'      => $this->group->uuid,
        ]));

        $response->assertNotFound();
    }
}
