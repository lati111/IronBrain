<?php

namespace Tests\Feature\Api\DnD\Restaurant\ServiceApi;

use App\Enum\DnD\Restaurant\OrderMeal;
use App\Enum\DnD\Restaurant\VisitStage;
use App\Models\DnD\Restaurant\Customer;
use App\Models\DnD\Restaurant\Guest;
use App\Models\DnD\Restaurant\GuestGroup;
use App\Models\DnD\Restaurant\GuestPreset;
use App\Models\DnD\Restaurant\Order;
use App\Models\DnD\Restaurant\OrderItem;
use App\Models\DnD\Restaurant\Restaurant;
use App\Models\DnD\Restaurant\Table;
use App\Service\DnD\Restaurant\GuestlistService;
use App\Service\DnD\Restaurant\ShiftService;
use Carbon\Carbon;
use Tests\Feature\AbstractFeatureTester;
use Tests\Traits\DnD\RestaurantTestHelper;

/**
 * Covers how long customers from the guestlist stay. As their order is served they look into staying on, for lunch when
 * the rush is on or about to start, or for another meal otherwise, and order again once they have eaten. Nobody stays
 * past their longest stay or closing time, after which they pay and leave
 */
class VisitTest extends AbstractFeatureTester
{
    use RestaurantTestHelper;

    private Restaurant $restaurant;
    private Table $table;
    private Customer $bilbo;

    private function startAt(string $time): void
    {
        $this->restaurant = $this->createTestRestaurant($this->getAdminUser());
        app(ShiftService::class)->startService($this->restaurant, $time);
        $this->restaurant->refresh();

        $this->table = $this->createTestTable($this->restaurant, null, 4, 'Booth');
        $this->assignTestWaiter($this->table);
        $this->bilbo = $this->createTestCustomer($this->restaurant, $this->table, 'Bilbo', 1);
    }

    private function advance(int $minutes): void
    {
        $this->withHeaders(['Accept' => 'application/json'])->actingAs($this->getAdminUser())
            ->postJson(route('api.dnd.restaurant.service.time', ['restaurant_uuid' => $this->restaurant->uuid]), ['advance' => $minutes])
            ->assertOk();
    }

    /**
     * Puts the customer on a visit that started at a time, with a portion they finished eating right now
     * @param string $arrived When they arrived, as H:i
     * @param int $stay The stay duration in minutes
     * @param int $max The longest stay in minutes
     * @param array<string, int> $chances The chance of the lunch and extended meals
     */
    private function visit(string $arrived, int $stay = 60, int $max = 120, array $chances = []): void
    {
        $day = $this->restaurant->date->format('Y-m-d');
        $start = Carbon::parse($day . ' ' . $arrived);
        $hardEnd = $start->copy()->addMinutes($max)->min(Carbon::parse($day . ' 22:00'));
        $format = GuestlistService::VISIT_FORMAT;

        $meals = [];
        foreach ([OrderMeal::LUNCH, OrderMeal::EXTENDED] as $meal) {
            $meals[$meal] = ['chance' => $chances[$meal] ?? 100, 'budget' => null, 'auto_order' => []];
        }

        $this->bilbo->visit = [
            'stage' => VisitStage::EATING,
            'since' => $start->format($format),
            'at' => null,
            'meal' => OrderMeal::MAIN,
            'rolled' => [],
            'extension' => [$stay, $stay],
            'ends_at' => $start->copy()->addMinutes($stay)->min($hardEnd)->format($format),
            'hard_end' => $hardEnd->format($format),
            'meals' => $meals,
        ];
        $this->bilbo->save();

        $now = $this->restaurant->fresh()->getNow();
        $order = new Order();
        $order->restaurant_uuid = $this->restaurant->uuid;
        $order->table_uuid = $this->table->uuid;
        $order->status = Order::STATUS_FULFILLED;
        $order->ordered_at = $start;
        $order->save();

        $item = new OrderItem();
        $item->order_uuid = $order->uuid;
        $item->customer_uuid = $this->bilbo->uuid;
        $item->name = 'Stew';
        $item->price = 5;
        $item->served_at = $now;
        $item->consumed_at = $now;
        $item->save();
    }

    /** Gets when the visit of the customer last started eating, and when it ends, as H:i */
    private function visitTimes(): array
    {
        $visit = $this->bilbo->fresh()->visit;
        return [substr($visit['since'], 11, 5), substr($visit['ends_at'], 11, 5)];
    }

    public function test_a_customer_leaves_when_their_stay_is_over(): void
    {
        $this->startAt('09:00');
        $this->visit('09:00', 60, 120, [OrderMeal::EXTENDED => 0]);

        $this->advance(59);
        $this->assertNotNull($this->bilbo->fresh()->table_uuid);

        $this->advance(2);
        $this->assertNull($this->bilbo->fresh()->table_uuid);
        $this->assertNull($this->bilbo->fresh()->visit);
    }

    public function test_the_order_is_paid_once_the_last_customer_leaves(): void
    {
        $this->startAt('09:00');
        $this->visit('09:00', 60, 120, [OrderMeal::EXTENDED => 0]);

        $this->advance(61);

        $this->assertEquals(Order::STATUS_FINISHED, Order::where('table_uuid', $this->table->uuid)->first()->status);
    }

    public function test_the_order_stays_open_while_someone_else_is_still_seated(): void
    {
        $this->startAt('09:00');
        $this->createTestCustomer($this->restaurant, $this->table, 'Frodo', 2);
        $this->visit('09:00', 60, 120, [OrderMeal::EXTENDED => 0]);

        $this->advance(61);

        $this->assertNull($this->bilbo->fresh()->table_uuid);
        $this->assertEquals(Order::STATUS_FULFILLED, Order::where('table_uuid', $this->table->uuid)->first()->status);
    }

    public function test_customers_without_a_visit_are_left_alone(): void
    {
        $this->startAt('09:00');

        $this->advance(600);

        $this->assertNotNull($this->bilbo->fresh()->table_uuid);
    }

    public function test_a_stay_is_extended_by_the_extension_and_a_meal_is_ordered(): void
    {
        $this->startAt('15:00');
        $this->visit('15:00', 60, 90);

        $this->advance(61);

        // The stay is extended from when it was to end, but cannot go past the longest stay
        $this->assertEquals(['16:00', '16:30'], $this->visitTimes());
        $this->assertEquals(OrderMeal::EXTENDED, $this->bilbo->fresh()->visit['meal']);
        // Ordering again adds a round to the order rather than placing another
        $this->assertEquals(1, Order::where('table_uuid', $this->table->uuid)->count());
        $this->assertEquals(2, Order::where('table_uuid', $this->table->uuid)->value('round'));
    }

    public function test_the_decision_to_stay_is_made_when_the_order_is_served(): void
    {
        $this->startAt('15:00');
        $this->visit('15:00', 60, 120);
        OrderItem::where('customer_uuid', $this->bilbo->uuid)->update(['consumed_at' => null]);

        $this->advance(5);

        // Still eating, but they already know they stay on and when they order again
        $visit = $this->bilbo->fresh()->visit;
        $this->assertEquals(VisitStage::ORDERING, $visit['stage']);
        $this->assertEquals(1, Order::where('table_uuid', $this->table->uuid)->count());
    }

    public function test_the_owner_sees_how_long_a_customer_stays_and_when_they_order_again(): void
    {
        $this->startAt('15:00');
        $this->visit('15:00', 60, 90);

        $floor = fn () => collect($this->withHeaders(['Accept' => 'application/json'])->actingAs($this->getAdminUser())
            ->get(route('api.dnd.restaurant.floor.get', ['restaurant_uuid' => $this->restaurant->uuid]))->json('data.customers'))
            ->firstWhere('uuid', $this->bilbo->uuid)['visit'];

        $this->assertEquals(['stage' => 'eating', 'ends_at' => '16:00', 'at' => null, 'meal' => 'main'], $floor());

        $visit = $this->bilbo->visit;
        $visit['stage'] = VisitStage::ORDERING;
        $visit['meal'] = OrderMeal::EXTENDED;
        $visit['at'] = '2000-01-01 16:10:00';
        $visit['ends_at'] = '2000-01-01 16:30:00';
        $this->bilbo->visit = $visit;
        $this->bilbo->save();

        $this->assertEquals(['stage' => 'ordering', 'ends_at' => '16:30', 'at' => '16:10', 'meal' => 'extended'], $floor());
    }

    public function test_the_stay_is_only_extended_when_the_roll_succeeds(): void
    {
        $this->startAt('15:00');
        $this->visit('15:00', 60, 120, [OrderMeal::EXTENDED => 0]);

        $this->advance(61);

        $this->assertNull($this->bilbo->fresh()->table_uuid);
        $this->assertEquals(1, Order::where('table_uuid', $this->table->uuid)->count());
    }

    public function test_an_extended_stay_stops_short_of_the_lunch_rush(): void
    {
        $this->startAt('10:00');
        $this->visit('10:00', 60, 240);

        $this->advance(61);

        $this->assertEquals(['11:00', '11:50'], $this->visitTimes());
    }

    public function test_a_stay_ending_in_the_lunch_rush_is_not_extended_for_another_meal(): void
    {
        $this->startAt('11:30');
        $this->visit('10:50', 60, 240, [OrderMeal::LUNCH => 0]);

        $this->advance(31);

        $this->assertNull($this->bilbo->fresh()->visit);
    }

    public function test_a_customer_can_stay_for_lunch(): void
    {
        $this->startAt('11:30');
        $this->visit('11:00', 60, 120);

        $this->advance(60);

        // They order within the rush, and stay a stay duration from then, as far as the longest stay lets them
        [$since, $endsAt] = $this->visitTimes();
        $this->assertEquals(OrderMeal::LUNCH, $this->bilbo->fresh()->visit['meal']);
        $this->assertGreaterThanOrEqual('11:50', $since);
        $this->assertLessThanOrEqual('12:30', $since);
        $this->assertGreaterThanOrEqual('12:00', $endsAt);
        $this->assertLessThanOrEqual('13:00', $endsAt);
        // Ordering again adds a round to the order rather than placing another
        $this->assertEquals(1, Order::where('table_uuid', $this->table->uuid)->count());
        $this->assertEquals(2, Order::where('table_uuid', $this->table->uuid)->value('round'));
    }

    public function test_a_customer_may_turn_lunch_down(): void
    {
        $this->startAt('11:30');
        $this->visit('11:00', 60, 120, [OrderMeal::LUNCH => 0]);

        $this->advance(31);

        $this->assertNull($this->bilbo->fresh()->table_uuid);
        $this->assertEquals(1, Order::where('table_uuid', $this->table->uuid)->count());
    }

    public function test_lunch_needs_enough_of_the_rush_left_within_the_longest_stay(): void
    {
        $this->startAt('12:45');
        $this->visit('12:00', 60, 60);

        $this->advance(16);

        // Only a quarter of an hour is left of their visit
        $this->assertNull($this->bilbo->fresh()->table_uuid);
        $this->assertEquals(1, Order::where('table_uuid', $this->table->uuid)->count());
    }

    public function test_nobody_stays_past_closing(): void
    {
        $this->startAt('21:00');
        $this->visit('20:30', 60, 240);

        $this->advance(61);

        $this->assertNull($this->bilbo->fresh()->table_uuid);
    }

    public function test_a_customer_at_the_entrance_is_sent_off_when_their_visit_is_over(): void
    {
        $this->startAt('09:00');
        $this->visit('09:00', 60, 60);
        $this->bilbo->table_uuid = null;
        $this->bilbo->seat = null;
        $this->bilbo->entered_at = $this->restaurant->getNow();
        $this->bilbo->save();

        $this->advance(59);
        $this->assertNotNull($this->bilbo->fresh()->entered_at);

        $this->advance(2);
        $this->assertNull($this->bilbo->fresh()->entered_at);
        $this->assertNull($this->bilbo->fresh()->visit);
    }

    public function test_ending_the_service_ends_the_visits(): void
    {
        $this->startAt('09:00');
        $this->visit('09:00');

        app(ShiftService::class)->endService($this->restaurant->fresh());

        $this->assertNull($this->bilbo->fresh()->visit);
    }

    public function test_guests_arrive_for_their_stay_and_longest_stay(): void
    {
        $this->startAt('09:00');
        $preset = new GuestPreset();
        $preset->restaurant_uuid = $this->restaurant->uuid;
        $preset->name = 'Villager';
        $preset->stay_min = 45;
        $preset->stay_max = 45;
        $preset->max_stay = 90;
        $preset->meals = [OrderMeal::LUNCH => ['chance' => 40, 'budget' => 12]];
        $preset->auto_order = [['type' => 'meal', 'meal' => OrderMeal::LUNCH]];
        $preset->save();

        $group = new GuestGroup();
        $group->restaurant_uuid = $this->restaurant->uuid;
        $group->date = $this->restaurant->date;
        $group->save();
        $guest = new Guest();
        $guest->restaurant_uuid = $this->restaurant->uuid;
        $guest->group_uuid = $group->uuid;
        $guest->preset_uuid = $preset->uuid;
        $guest->date = $this->restaurant->date;
        $guest->save();

        app(GuestlistService::class)->addGroup($this->restaurant, $group);

        $customer = Customer::where('restaurant_uuid', $this->restaurant->uuid)->where('name', 'Villager')->first();
        $visit = $customer->visit;
        $this->assertEquals(VisitStage::EATING, $visit['stage']);
        $this->assertEquals('09:45', substr($visit['ends_at'], 11, 5));
        $this->assertEquals('10:30', substr($visit['hard_end'], 11, 5));
        $this->assertEquals(40, $visit['meals'][OrderMeal::LUNCH]['chance']);
        $this->assertEquals(12, $visit['meals'][OrderMeal::LUNCH]['budget']);
        $this->assertCount(1, $visit['meals'][OrderMeal::LUNCH]['auto_order']);
        $this->assertEquals(1, $customer->eating_speed);
    }
}
