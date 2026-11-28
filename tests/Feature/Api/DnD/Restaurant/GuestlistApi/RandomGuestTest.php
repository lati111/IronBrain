<?php

namespace Tests\Feature\Api\DnD\Restaurant\GuestlistApi;

use App\Models\DnD\Restaurant\Customer;
use App\Models\DnD\Restaurant\Guest;
use App\Models\DnD\Restaurant\GuestGroup;
use App\Models\DnD\Restaurant\GuestPreset;
use App\Models\DnD\Restaurant\Restaurant;
use Tests\Feature\AbstractFeatureTester;
use Tests\Traits\DnD\RestaurantTestHelper;

class RandomGuestTest extends AbstractFeatureTester
{
    use RestaurantTestHelper;

    private Restaurant $restaurant;
    private GuestGroup $group;
    private GuestPreset $preset;

    public function setUp(): void
    {
        parent::setUp();
        $this->restaurant = $this->createTestRestaurant($this->getAdminUser());

        $this->group = new GuestGroup();
        $this->group->restaurant_uuid = $this->restaurant->uuid;
        $this->group->date = $this->restaurant->date->copy();
        $this->group->save();

        $this->preset = new GuestPreset();
        $this->preset->restaurant_uuid = $this->restaurant->uuid;
        $this->preset->name = 'Thirsty villager';
        $this->preset->budget = 15;
        $this->preset->auto_order = [['type' => 'drink', 'tags' => [], 'budget' => 4]];
        $this->preset->save();
    }

    /** Posts to the API as the owner of the restaurant */
    private function postAsOwner(string $route, array $parameters = [], ?Restaurant $restaurant = null, array $routeParameters = [])
    {
        return $this->actingAs($this->getAdminUser())->withHeaders(['Accept' => 'application/json'])->post(
            route($route, ['restaurant_uuid' => ($restaurant ?? $this->restaurant)->uuid] + $routeParameters),
            $parameters
        );
    }

    /** Adds a random guest of the preset to the group */
    private function addRandomGuest(): void
    {
        $this->postAsOwner('api.dnd.restaurant.guestlist.guest.add', ['preset_uuid' => $this->preset->uuid, 'group_uuid' => $this->group->uuid])
            ->assertCreated();
    }

    public function test_random_guest_is_described_by_its_preset(): void
    {
        $response = $this->postAsOwner('api.dnd.restaurant.guestlist.guest.add', ['preset_uuid' => $this->preset->uuid, 'group_uuid' => $this->group->uuid]);

        $response->assertCreated();
        $guest = $response->json('data.groups.0.guests.0');
        $this->assertTrue($guest['random']);
        $this->assertEquals('Thirsty villager', $guest['name']);
        $this->assertEquals(15, $guest['budget']);
        $this->assertEquals('drink', $guest['auto_order'][0]['type']);
    }

    public function test_preset_of_another_restaurant_is_not_found(): void
    {
        $other = $this->createTestRestaurant($this->getRandomUser(), 'Someone else');
        $preset = new GuestPreset();
        $preset->restaurant_uuid = $other->uuid;
        $preset->name = 'Stranger';
        $preset->save();

        $response = $this->postAsOwner('api.dnd.restaurant.guestlist.guest.add', ['preset_uuid' => $preset->uuid, 'group_uuid' => $this->group->uuid]);

        $response->assertNotFound();
    }

    public function test_random_guest_can_be_added_without_a_group_and_more_than_once(): void
    {
        $this->postAsOwner('api.dnd.restaurant.guestlist.guest.add', ['preset_uuid' => $this->preset->uuid])->assertCreated();
        $response = $this->postAsOwner('api.dnd.restaurant.guestlist.guest.add', ['preset_uuid' => $this->preset->uuid]);

        $response->assertCreated();
        $this->assertCount(2, $response->json('data.unassigned'));
        $this->assertNull($response->json('data.unassigned.0.group_uuid'));
    }

    public function test_random_guest_can_be_moved_between_groups(): void
    {
        $this->addRandomGuest();
        $guest = Guest::first();

        $response = $this->postAsOwner('api.dnd.restaurant.guestlist.guest.move', [], null, ['guest_uuid' => $guest->uuid]);

        $response->assertOk();
        $this->assertNull($guest->fresh()->group_uuid);
        $this->assertCount(1, $response->json('data.unassigned'));
    }

    public function test_random_guest_cannot_be_edited_on_its_own(): void
    {
        $this->addRandomGuest();
        $guest = Guest::first();

        $response = $this->postAsOwner('api.dnd.restaurant.guestlist.guest.edit', ['name' => 'Someone'], null, ['guest_uuid' => $guest->uuid]);

        $response->assertBadRequest();
    }

    public function test_random_guest_quantity_defaults_to_one(): void
    {
        $this->addRandomGuest();

        $this->assertEquals(1, Guest::first()->fresh()->quantity);
    }

    public function test_random_guest_quantity_can_be_set(): void
    {
        $this->addRandomGuest();
        $guest = Guest::first();

        $response = $this->postAsOwner('api.dnd.restaurant.guestlist.guest.edit', ['quantity' => 3], null, ['guest_uuid' => $guest->uuid]);

        $response->assertOk();
        $this->assertEquals(3, $response->json('data.groups.0.guests.0.quantity'));
    }

    public function test_random_guest_quantity_validation(): void
    {
        $this->addRandomGuest();
        $guest = Guest::first();

        foreach ([0, 21, 'many'] as $quantity) {
            $this->postAsOwner('api.dnd.restaurant.guestlist.guest.edit', ['quantity' => $quantity], null, ['guest_uuid' => $guest->uuid])->assertBadRequest();
        }
    }

    public function test_random_guest_with_a_quantity_is_put_in_a_group(): void
    {
        $this->postAsOwner('api.dnd.restaurant.guestlist.guest.add', ['preset_uuid' => $this->preset->uuid])->assertCreated();
        $guest = Guest::first();

        $response = $this->postAsOwner('api.dnd.restaurant.guestlist.guest.edit', ['quantity' => 2], null, ['guest_uuid' => $guest->uuid]);

        $response->assertOk();
        $this->assertCount(0, $response->json('data.unassigned'));
        $this->assertEquals(2, GuestGroup::count());
        $this->assertContains($guest->fresh()->group_uuid, array_column($response->json('data.groups'), 'uuid'));
    }

    public function test_random_guest_with_a_quantity_arrives_as_that_many_customers(): void
    {
        $this->addRandomGuest();
        $guest = Guest::first();
        $this->postAsOwner('api.dnd.restaurant.guestlist.guest.edit', ['quantity' => 3], null, ['guest_uuid' => $guest->uuid])->assertOk();

        $response = $this->postAsOwner('api.dnd.restaurant.floor.guestgroup.add', [], null, ['group_uuid' => $this->group->uuid]);

        $response->assertOk();
        $customers = Customer::where('restaurant_uuid', $this->restaurant->uuid)->get();
        $this->assertCount(3, $customers);
        $this->assertCount(3, $customers->whereNotNull('entered_at'));
    }

    public function test_editing_a_preset_changes_its_random_guests(): void
    {
        $this->addRandomGuest();

        $response = $this->postAsOwner('api.dnd.restaurant.guestlist.preset.edit', ['name' => 'Rowdy villager'], null, ['preset_uuid' => $this->preset->uuid]);

        $response->assertOk();
        $this->assertEquals('Rowdy villager', $response->json('data.groups.0.guests.0.name'));
    }

    public function test_deleting_a_preset_removes_its_random_guests(): void
    {
        $this->addRandomGuest();

        $response = $this->postAsOwner('api.dnd.restaurant.guestlist.preset.delete', [], null, ['preset_uuid' => $this->preset->uuid]);

        $response->assertOk();
        $this->assertEquals(0, Guest::count());
        $this->assertCount(0, $response->json('data.presets'));
    }

    public function test_random_guests_arrive_as_separate_customers(): void
    {
        $this->addRandomGuest();
        $this->addRandomGuest();

        $this->postAsOwner('api.dnd.restaurant.floor.guestgroup.add', [], null, ['group_uuid' => $this->group->uuid])->assertOk();
        $this->postAsOwner('api.dnd.restaurant.floor.guestgroup.add', [], null, ['group_uuid' => $this->group->uuid])->assertOk();

        $customers = Customer::where('restaurant_uuid', $this->restaurant->uuid)->get();
        $this->assertCount(4, $customers);
        $this->assertEquals(['Thirsty villager'], $customers->pluck('name')->unique()->values()->all());
        $this->assertEquals('drink', $customers[0]->auto_order[0]['type']);
        $this->assertEquals(15, $customers[0]->budget);
        $this->assertCount(4, $customers->pluck('uuid')->unique());
    }

    /** Sends the group to the entrance, where its random guests arrive as customers */
    private function arrive(): void
    {
        $this->postAsOwner('api.dnd.restaurant.floor.guestgroup.add', [], null, ['group_uuid' => $this->group->uuid])->assertOk();
    }

    public function test_customers_of_random_guests_are_temporary(): void
    {
        $this->addRandomGuest();
        $this->arrive();

        $guest = Guest::first();
        $this->assertEquals($guest->uuid, Customer::first()->guest_uuid);
    }

    public function test_deleting_a_random_guest_deletes_its_customers(): void
    {
        $this->addRandomGuest();
        $this->addRandomGuest();
        $this->arrive();
        $guest = Guest::first();

        $this->postAsOwner('api.dnd.restaurant.guestlist.guest.delete', [], null, ['guest_uuid' => $guest->uuid])->assertOk();

        $this->assertEquals(1, Customer::count());
        $this->assertNotEquals($guest->uuid, Customer::first()->guest_uuid);
    }

    public function test_customers_of_random_guests_are_not_in_the_sidebar(): void
    {
        $this->createTestCustomer($this->restaurant, null, 'Aragorn');
        $this->addRandomGuest();
        $this->arrive();

        $response = $this->postAsOwner('api.dnd.restaurant.guestlist.guest.add', ['preset_uuid' => $this->preset->uuid, 'group_uuid' => $this->group->uuid]);

        $this->assertEquals(['Aragorn'], array_column($response->json('data.customers'), 'name'));
    }

    public function test_customers_of_random_guests_are_on_the_floor_only_while_they_are_there(): void
    {
        $this->addRandomGuest();
        $this->arrive();
        $url = route('api.dnd.restaurant.floor.get', ['restaurant_uuid' => $this->restaurant->uuid]);
        $get = fn () => $this->actingAs($this->getAdminUser())->withHeaders(['Accept' => 'application/json'])->getJson($url)->json('data.customers');

        $here = $get();
        $this->assertCount(1, $here);
        $this->assertTrue($here[0]['temporary']);

        Customer::query()->update(['entered_at' => null]);
        $this->assertCount(0, $get());
    }
}
