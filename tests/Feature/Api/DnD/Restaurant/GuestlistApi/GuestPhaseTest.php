<?php

namespace Tests\Feature\Api\DnD\Restaurant\GuestlistApi;

use App\Models\DnD\Restaurant\Customer;
use App\Models\DnD\Restaurant\Guest;
use App\Models\DnD\Restaurant\GuestGroup;
use App\Models\DnD\Restaurant\Restaurant;
use Illuminate\Testing\TestResponse;
use Tests\Feature\AbstractFeatureTester;
use Tests\Traits\DnD\RestaurantTestHelper;

/**
 * Covers the phase of the day groups and individual guests are expected in, and the order the guestlist is shown in
 */
class GuestPhaseTest extends AbstractFeatureTester
{
    use RestaurantTestHelper;

    private Restaurant $restaurant;
    private Customer $bilbo;

    public function setUp(): void
    {
        parent::setUp();
        $this->restaurant = $this->createTestRestaurant($this->getAdminUser());
        $this->bilbo = $this->createTestCustomer($this->restaurant, null, 'Bilbo Baggins');
    }

    /** Posts to a guestlist route as the owner of the restaurant */
    private function postAsOwner(string $route, array $parameters = [], array $routeParameters = []): TestResponse
    {
        return $this->actingAs($this->getAdminUser())->withHeaders(['Accept' => 'application/json'])->post(
            route('api.dnd.restaurant.guestlist.' . $route, ['restaurant_uuid' => $this->restaurant->uuid] + $routeParameters),
            $parameters
        );
    }

    private function createGroup(string $phase): GuestGroup
    {
        $group = new GuestGroup();
        $group->restaurant_uuid = $this->restaurant->uuid;
        $group->date = '1492-03-01';
        $group->phase = $phase;
        $group->save();

        return $group;
    }

    public function test_groups_are_ordered_by_phase(): void
    {
        $afternoon = $this->createGroup('afternoon');
        $opening = $this->createGroup('opening');
        $lunch = $this->createGroup('lunch_rush');

        $response = $this->actingAs($this->getAdminUser())->getJson(route('api.dnd.restaurant.guestlist.get', ['restaurant_uuid' => $this->restaurant->uuid]));

        $this->assertEquals([$opening->uuid, $lunch->uuid, $afternoon->uuid], array_column($response->json('data.groups'), 'uuid'));
    }

    public function test_group_phase_can_be_changed(): void
    {
        $group = $this->createGroup('opening');
        $this->postAsOwner('guest.add', ['customer_uuid' => $this->bilbo->uuid, 'group_uuid' => $group->uuid]);

        $response = $this->postAsOwner('group.edit', ['phase' => 'morning'], ['group_uuid' => $group->uuid]);

        $response->assertOk();
        $this->assertEquals('morning', $group->fresh()->phase);
        $this->assertEquals('morning', Guest::first()->phase);
    }

    public function test_group_phase_must_exist(): void
    {
        $group = $this->createGroup('opening');

        $this->postAsOwner('group.edit', ['phase' => 'evening'], ['group_uuid' => $group->uuid])->assertBadRequest();
    }

    public function test_individual_guest_phase_can_be_set_and_is_listed_in_order(): void
    {
        $afternoon = $this->postAsOwner('guest.add', ['customer_uuid' => $this->bilbo->uuid, 'phase' => 'afternoon', 'date' => '1492-03-01']);
        $group = $this->createGroup('morning');

        $afternoon->assertCreated();
        $response = $this->postAsOwner('guest.edit', ['phase' => 'lunch_rush', 'date' => '1492-03-01'], ['guest_uuid' => $afternoon->json('data.uuid')]);

        $response->assertOk();
        $this->assertEquals('lunch_rush', $response->json('data.unassigned.0.phase'));
        $this->assertEquals([$group->uuid], array_column($response->json('data.groups'), 'uuid'));
    }

    public function test_moving_into_a_group_takes_its_phase(): void
    {
        $group = $this->createGroup('afternoon');
        $guest = $this->postAsOwner('guest.add', ['customer_uuid' => $this->bilbo->uuid, 'date' => '1492-03-01']);

        $this->postAsOwner('guest.move', ['group_uuid' => $group->uuid], ['guest_uuid' => $guest->json('data.uuid')])->assertOk();

        $this->assertEquals('afternoon', Guest::first()->phase);
    }
}
