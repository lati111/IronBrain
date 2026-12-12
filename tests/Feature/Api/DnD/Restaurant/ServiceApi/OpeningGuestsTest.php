<?php

namespace Tests\Feature\Api\DnD\Restaurant\ServiceApi;

use App\Models\DnD\Restaurant\Customer;
use App\Models\DnD\Restaurant\Guest;
use App\Models\DnD\Restaurant\GuestGroup;
use App\Models\DnD\Restaurant\GuestPreset;
use App\Models\DnD\Restaurant\Order;
use App\Models\DnD\Restaurant\Restaurant;
use App\Models\DnD\Restaurant\RestaurantUser;
use App\Service\DnD\Restaurant\GuestlistService;
use App\Service\DnD\Restaurant\ShiftService;
use Tests\Feature\AbstractFeatureTester;
use Tests\Traits\DnD\RestaurantTestHelper;

/**
 * Covers guests arriving at the entrance during service, which opens at 08:00 and closes at 22:00 in the tests
 */
class OpeningGuestsTest extends AbstractFeatureTester
{
    use RestaurantTestHelper;

    private Restaurant $restaurant;
    private GuestPreset $preset;

    public function setUp(): void
    {
        parent::setUp();
        $this->restaurant = $this->createTestRestaurant($this->getAdminUser());

        $this->preset = new GuestPreset();
        $this->preset->restaurant_uuid = $this->restaurant->uuid;
        $this->preset->name = 'Villager';
        $this->preset->save();
    }

    /** Puts a random guest on the guestlist of the restaurant's current day */
    private function addGuest(string $phase, int $quantity = 1): Guest
    {
        $guest = new Guest();
        $guest->restaurant_uuid = $this->restaurant->uuid;
        $guest->date = $this->restaurant->date->format('Y-m-d');
        $guest->phase = $phase;
        $guest->preset_uuid = $this->preset->uuid;
        $guest->quantity = $quantity;
        $guest->save();

        return $guest;
    }

    private function setTime(string $time): void
    {
        $this->withHeaders(['Accept' => 'application/json'])->actingAs($this->getAdminUser())
            ->postJson(route('api.dnd.restaurant.service.time', ['restaurant_uuid' => $this->restaurant->uuid]), ['time' => $time])->assertOk();
    }

    /** Describes the guestlist's groups as the service lists them */
    private function describeGroups(): array
    {
        return app(GuestlistService::class)->describeGroups($this->restaurant->refresh());
    }

    public function test_opening_guests_arrive_when_the_service_starts_at_opening_time(): void
    {
        $this->addGuest('opening', 2);
        $this->addGuest('morning');

        app(ShiftService::class)->startService($this->restaurant, '08:00');

        $this->assertEquals(2, Customer::whereNotNull('entered_at')->count());
        $opening = array_values(array_filter($this->describeGroups(), fn (array $group) => $group['phase'] === 'opening'));
        $this->assertCount(1, $opening);
        $this->assertTrue($opening[0]['added']);
        $this->assertEquals('08:00', $opening[0]['arrives_at']);
    }

    public function test_opening_guests_arrive_only_once(): void
    {
        $this->addGuest('opening');
        app(ShiftService::class)->startService($this->restaurant, '08:00');

        $this->setTime('09:00');
        $this->setTime('09:30');

        $this->assertEquals(1, Customer::count());
        $this->assertEquals(1, GuestGroup::whereNotNull('added_at')->count());
    }

    public function test_service_started_later_admits_the_guests_that_are_due(): void
    {
        $this->addGuest('opening');

        app(ShiftService::class)->startService($this->restaurant, '09:30');

        $this->assertEquals(1, Customer::count());
    }

    public function test_arrivals_are_spread_over_their_phase(): void
    {
        foreach (['morning', 'lunch_rush', 'afternoon'] as $phase) {
            for ($count = 0; $count < 6; $count++) {
                $this->addGuest($phase);
            }
        }

        app(ShiftService::class)->startService($this->restaurant, '08:00');
        $groups = $this->describeGroups();

        $windows = ['morning' => ['08:30', '11:50'], 'lunch_rush' => ['11:50', '12:45'], 'afternoon' => ['13:15', '21:30']];
        foreach ($windows as $phase => [$first, $last]) {
            $times = array_column(array_filter($groups, fn (array $group) => $group['phase'] === $phase), 'arrives_at');
            $this->assertCount(6, $times);
            foreach ($times as $time) {
                $this->assertGreaterThanOrEqual($first, $time);
                $this->assertLessThanOrEqual($last, $time);
            }
            $this->assertGreaterThan(2, count(array_unique($times)));
        }
    }

    public function test_groups_arrive_when_the_clock_reaches_their_time(): void
    {
        $this->addGuest('lunch_rush');
        app(ShiftService::class)->startService($this->restaurant, '08:00');
        $time = $this->describeGroups()[0]['arrives_at'];

        $this->setTime('11:49');
        $this->assertEquals(0, Customer::count());

        $this->setTime($time);
        $this->assertEquals(1, Customer::count());
        $this->assertEquals($time, Customer::first()->entered_at->format('H:i'));
    }

    public function test_nobody_arrives_after_the_last_arrival_before_closing(): void
    {
        $this->addGuest('afternoon');
        app(ShiftService::class)->startService($this->restaurant, '08:00');

        $this->setTime('21:30');

        $this->assertEquals(1, Customer::count());
    }

    public function test_several_customers_arrive_as_a_party(): void
    {
        $this->addGuest('opening', 3);
        $this->addGuest('opening');

        app(ShiftService::class)->startService($this->restaurant, '08:00');

        $group = GuestGroup::whereHas('Guests', fn ($query) => $query->where('quantity', 3))->first();
        $this->assertEquals(3, Customer::where('guest_group_uuid', $group->uuid)->count());
        $this->assertEquals(1, Customer::whereNull('guest_group_uuid')->count());
    }

    public function test_party_is_seated_together_in_one_go(): void
    {
        $this->addGuest('opening', 3);
        $table = $this->createTestTable($this->restaurant, null, 4, 'Booth');
        app(ShiftService::class)->startService($this->restaurant, '08:00');
        $group = GuestGroup::first();

        $this->withHeaders(['Accept' => 'application/json'])->actingAs($this->getAdminUser())
            ->postJson(route('api.dnd.restaurant.floor.guestgroup.seat', ['restaurant_uuid' => $this->restaurant->uuid, 'group_uuid' => $group->uuid]), ['table_uuid' => $table->uuid])
            ->assertOk();

        $this->assertEquals(3, Customer::where('table_uuid', $table->uuid)->count());
        $this->assertEquals([1, 2, 3], Customer::where('table_uuid', $table->uuid)->orderBy('seat')->pluck('seat')->all());
    }

    public function test_a_player_seating_a_party_has_the_order_taken_before_the_time_stops(): void
    {
        $this->addGuest('opening', 3);
        $this->addGuest('opening', 2);
        $table = $this->createTestTable($this->restaurant, null, 4, 'Booth');
        $player = $this->getRandomUser(['dnd_restaurant.access']);
        $this->grantRestaurantAccess($this->restaurant, $player, RestaurantUser::ROLE_PLAYER);
        $waiter = $this->createTestEmployee($this->restaurant, null, 'Waiter');
        $waiter->player_uuid = $player->uuid;
        $waiter->save();
        $table->employee_uuid = $waiter->uuid;
        $table->save();
        app(ShiftService::class)->startService($this->restaurant, '08:00');
        $group = GuestGroup::find(Customer::whereNotNull('guest_group_uuid')->orderBy('entered_at')->value('guest_group_uuid'));

        $this->withHeaders(['Accept' => 'application/json'])->actingAs($player)
            ->postJson(route('api.dnd.restaurant.floor.guestgroup.seat', ['restaurant_uuid' => $this->restaurant->uuid, 'group_uuid' => $group->uuid]), ['table_uuid' => $table->uuid])
            ->assertOk();

        $this->assertEquals(2, Customer::where('table_uuid', $table->uuid)->count());
        $this->assertEquals(Order::STATUS_TAKEN, Order::where('table_uuid', $table->uuid)->value('status'));
    }

    public function test_party_needs_room_at_the_table(): void
    {
        $this->addGuest('opening', 3);
        $table = $this->createTestTable($this->restaurant, null, 2, 'Booth');
        app(ShiftService::class)->startService($this->restaurant, '08:00');
        $group = GuestGroup::first();

        $this->withHeaders(['Accept' => 'application/json'])->actingAs($this->getAdminUser())
            ->postJson(route('api.dnd.restaurant.floor.guestgroup.seat', ['restaurant_uuid' => $this->restaurant->uuid, 'group_uuid' => $group->uuid]), ['table_uuid' => $table->uuid])
            ->assertBadRequest();

        $this->assertEquals(0, Customer::whereNotNull('table_uuid')->count());
    }

    private function strike(GuestGroup $group): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders(['Accept' => 'application/json'])->actingAs($this->getAdminUser())
            ->post(route('api.dnd.restaurant.floor.guestgroup.strike', [
                'restaurant_uuid' => $this->restaurant->uuid,
                'group_uuid' => $group->uuid,
            ]));
    }

    public function test_a_struck_group_never_arrives(): void
    {
        $this->addGuest('morning');
        app(ShiftService::class)->startService($this->restaurant, '08:00');
        $group = GuestGroup::whereNull('added_at')->firstOrFail();

        $this->strike($group)->assertOk();
        $this->setTime('12:00');

        $this->assertEquals(0, Customer::count());
        $this->assertEquals(0, Guest::count());
        $this->assertEquals(0, GuestGroup::count());
    }

    public function test_a_group_that_arrived_cannot_be_struck(): void
    {
        $this->addGuest('opening');
        app(ShiftService::class)->startService($this->restaurant, '08:00');

        $this->strike(GuestGroup::firstOrFail())->assertUnprocessable();

        $this->assertEquals(1, Guest::count());
    }

    public function test_service_run_again_on_the_same_day_gets_its_guests_again(): void
    {
        $this->addGuest('opening');
        app(ShiftService::class)->startService($this->restaurant, '08:00');
        app(ShiftService::class)->endService($this->restaurant->refresh());
        Customer::query()->delete();

        app(ShiftService::class)->startService($this->restaurant->refresh(), '08:00');

        $this->assertEquals(1, Customer::count());
    }

    public function test_guest_added_during_service_arrives_that_day(): void
    {
        app(ShiftService::class)->startService($this->restaurant, '09:00');

        $this->withHeaders(['Accept' => 'application/json'])->actingAs($this->getAdminUser())
            ->postJson(route('api.dnd.restaurant.guestlist.guest.add', ['restaurant_uuid' => $this->restaurant->uuid]), ['preset_uuid' => $this->preset->uuid, 'phase' => 'morning'])
            ->assertCreated();

        $group = GuestGroup::firstOrFail();
        $this->assertNotNull($group->arrives_at);
        $this->assertGreaterThanOrEqual('09:00', $group->arrives_at->format('H:i'));
    }

    public function test_arrival_time_of_a_group_can_be_set(): void
    {
        $this->addGuest('morning');
        app(ShiftService::class)->startService($this->restaurant, '08:00');
        $group = GuestGroup::firstOrFail();

        $this->withHeaders(['Accept' => 'application/json'])->actingAs($this->getAdminUser())
            ->postJson(route('api.dnd.restaurant.floor.guestgroup.arrival', ['restaurant_uuid' => $this->restaurant->uuid, 'group_uuid' => $group->uuid]), ['arrives_at' => '10:15'])
            ->assertOk();

        $this->assertEquals('10:15', $group->fresh()->arrives_at->format('H:i'));
        $this->setTime('10:15');
        $this->assertEquals(1, Customer::count());
    }

    public function test_arrival_time_cannot_be_in_the_past(): void
    {
        $this->addGuest('morning');
        app(ShiftService::class)->startService($this->restaurant, '10:00');
        $group = GuestGroup::firstOrFail();

        $this->withHeaders(['Accept' => 'application/json'])->actingAs($this->getAdminUser())
            ->postJson(route('api.dnd.restaurant.floor.guestgroup.arrival', ['restaurant_uuid' => $this->restaurant->uuid, 'group_uuid' => $group->uuid]), ['arrives_at' => '09:00'])
            ->assertUnprocessable();
    }
}
