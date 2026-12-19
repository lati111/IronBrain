<?php

namespace Tests\Feature\Api\DnD\Restaurant\FinanceApi;

use App\Models\Auth\User;
use App\Models\DnD\Restaurant\Event;
use App\Models\DnD\Restaurant\Ingredient;
use App\Models\DnD\Restaurant\PileIngredient;
use App\Models\DnD\Restaurant\Restaurant;
use App\Models\DnD\Restaurant\RestaurantUser;
use App\Models\DnD\Restaurant\SupplyOrder;
use App\Models\DnD\Restaurant\Transaction;
use App\Service\DnD\Restaurant\WorkService;
use Carbon\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\Feature\AbstractFeatureTester;
use Tests\Traits\DnD\RestaurantTestHelper;

/**
 * Covers supply orders, which pay for ingredients and have them delivered to the pile on the same day every month, and
 * the overview that gathers the transactions between two dates
 */
class SupplyOrderTest extends AbstractFeatureTester
{
    use RestaurantTestHelper;

    private Restaurant $restaurant;
    private Ingredient $flour;

    public function setUp(): void
    {
        parent::setUp();
        $this->restaurant = $this->createTestRestaurant($this->getAdminUser());
        $this->restaurant->date = '2026-03-10';
        $this->restaurant->addMoney(1000);
        $this->restaurant->save();
        $this->flour = $this->createTestIngredient($this->restaurant, 1, 'Flour');
    }

    private function callApi(string $route, array $parameters = [], string $method = 'postJson', array $routeParameters = [], ?User $user = null): TestResponse
    {
        $routeParameters = array_merge(['restaurant_uuid' => $this->restaurant->uuid], $routeParameters);
        // Gets send their parameters in the query
        if ($method === 'getJson') $routeParameters += $parameters;

        return $this->withHeaders(['Accept' => 'application/json'])
            ->actingAs($user ?? $this->getAdminUser())
            ->$method(route($route, $routeParameters), $method === 'getJson' ? [] : $parameters);
    }

    private function createOrder(int $day, int $cost = 100, array $overrides = []): TestResponse
    {
        return $this->callApi('api.dnd.restaurant.finances.supply.create', $overrides + [
            'name' => 'Flour run',
            'day' => $day,
            'cost' => $cost,
            'items' => [['ingredient_uuid' => $this->flour->uuid, 'amount' => 5]],
        ]);
    }

    /** Moves the restaurant's date, as if the days in between had passed */
    private function setDate(string $date): void
    {
        $this->restaurant->date = $date;
        $this->restaurant->save();
    }

    private function advanceDay(): void
    {
        $this->callApi('api.dnd.restaurant.inventory.advance-day')->assertOk();
    }

    private function pile(): float
    {
        return (float) PileIngredient::where('restaurant_uuid', $this->restaurant->uuid)->where('ingredient_uuid', $this->flour->uuid)->sum('amount');
    }

    private function bits(): int
    {
        return $this->restaurant->fresh()->bits + $this->restaurant->fresh()->copper * 10 + $this->restaurant->fresh()->silver * 100 + $this->restaurant->fresh()->gold * 1000;
    }

    //| Setting up

    public function test_a_supply_order_can_be_set_up_and_listed(): void
    {
        $response = $this->createOrder(15)->assertCreated();

        $this->assertEquals('Supply order added', $response->json('message'));
        $order = $this->callApi('api.dnd.restaurant.finances.supply.get', [], 'getJson')->assertOk()->json('data.orders.0');
        $this->assertEquals('Flour run', $order['name']);
        $this->assertEquals(15, $order['day']);
        $this->assertEquals('Flour', $order['items'][0]['name']);
        $this->assertEquals(5, $order['items'][0]['amount']);
    }

    public function test_it_can_be_cancelled(): void
    {
        $uuid = $this->createOrder(15)->json('data.uuid');

        $this->callApi('api.dnd.restaurant.finances.supply.delete', [], 'postJson', ['order_uuid' => $uuid])->assertOk();

        $this->assertEquals(0, SupplyOrder::where('restaurant_uuid', $this->restaurant->uuid)->count());
    }

    public function test_it_is_validated(): void
    {
        $this->createOrder(0)->assertBadRequest();
        $this->createOrder(32)->assertBadRequest();
        $this->createOrder(5, 0)->assertBadRequest();
        $this->createOrder(5, 100, ['name' => ''])->assertBadRequest();
        $this->createOrder(5, 100, ['items' => []])->assertBadRequest();
        $this->createOrder(5, 100, ['items' => [['ingredient_uuid' => $this->flour->uuid, 'amount' => 0]]])->assertBadRequest();
        $this->createOrder(5, 100, ['items' => [['ingredient_uuid' => '00000000-0000-0000-0000-000000000000', 'amount' => 1]]])->assertBadRequest();
    }

    public function test_ingredients_of_another_restaurant_cannot_be_ordered(): void
    {
        $other = $this->createTestRestaurant($this->getAdminUser(), 'Other');
        $foreign = $this->createTestIngredient($other, 1, 'Foreign');

        $this->createOrder(5, 100, ['items' => [['ingredient_uuid' => $foreign->uuid, 'amount' => 1]]])->assertBadRequest();
    }

    public function test_players_cannot_manage_them(): void
    {
        $player = $this->getRandomUser(['dnd_restaurant.access']);
        $this->grantRestaurantAccess($this->restaurant, $player, RestaurantUser::ROLE_PLAYER);

        $this->callApi('api.dnd.restaurant.finances.supply.get', [], 'getJson', [], $player)->assertForbidden();
    }

    //| Delivery

    public function test_nothing_is_delivered_before_the_day_comes_round(): void
    {
        $this->createOrder(12)->assertCreated();
        $this->advanceDay();

        $this->assertEquals(0.0, $this->pile());
        $this->assertEquals(1000, $this->bits());
    }

    public function test_the_day_arriving_delivers_and_pays_for_the_order(): void
    {
        $this->createOrder(11)->assertCreated();
        $this->advanceDay();

        $this->assertEquals(5.0, $this->pile());
        $this->assertEquals(900, $this->bits());
        $transaction = Transaction::where('restaurant_uuid', $this->restaurant->uuid)->first();
        $this->assertEquals(Transaction::TYPE_SUPPLY, $transaction->type);
        $this->assertEquals('Flour run', $transaction->title);
        $this->assertEquals(-100, $transaction->amount);
        $this->assertTrue(Event::where('restaurant_uuid', $this->restaurant->uuid)->where('label', 'Supply order Flour run was delivered')->exists());
    }

    public function test_it_is_delivered_once_a_month(): void
    {
        $this->createOrder(11)->assertCreated();
        $this->advanceDay();
        $this->advanceDay();

        $this->assertEquals(5.0, $this->pile());
        $this->assertEquals(1, Transaction::where('restaurant_uuid', $this->restaurant->uuid)->count());

        $this->setDate('2026-04-10');
        $this->advanceDay();
        $this->assertEquals(2, Transaction::where('restaurant_uuid', $this->restaurant->uuid)->count());
    }

    public function test_it_can_be_delivered_today_as_well(): void
    {
        $this->createOrder(20, 100, ['deliver_now' => true])->assertCreated();

        $this->assertEquals(5.0, $this->pile());
        $this->assertEquals(900, $this->bits());
        $this->assertEquals(1, Transaction::where('restaurant_uuid', $this->restaurant->uuid)->where('type', Transaction::TYPE_SUPPLY)->count());

        // The next delivery is still on its day, not again right away
        $this->advanceDay();
        $this->assertEquals(5.0, $this->pile());
    }

    public function test_it_is_not_set_up_when_todays_delivery_cannot_be_paid_for(): void
    {
        $this->createOrder(20, 5000, ['deliver_now' => true])->assertBadRequest();

        $this->assertEquals(0, SupplyOrder::where('restaurant_uuid', $this->restaurant->uuid)->count());
        $this->assertEquals(1000, $this->bits());
    }

    public function test_an_order_set_up_on_its_own_day_waits_for_next_month(): void
    {
        $this->createOrder(10)->assertCreated();
        $this->advanceDay();

        $this->assertEquals(0.0, $this->pile());
    }

    public function test_the_last_day_of_a_short_month_stands_in_for_days_that_do_not_exist(): void
    {
        $this->setDate('2026-01-30');
        $this->createOrder(31)->assertCreated();
        $this->advanceDay();
        $this->advanceDay();
        $this->assertEquals(5.0, $this->pile());
        $this->assertEquals(1, Transaction::where('restaurant_uuid', $this->restaurant->uuid)->count());

        // February only has 28 days, so the order arrives on the 28th
        $this->setDate('2026-02-26');
        $this->advanceDay();
        $this->assertEquals(1, Transaction::where('restaurant_uuid', $this->restaurant->uuid)->count());
        $this->advanceDay();
        $this->assertEquals(2, Transaction::where('restaurant_uuid', $this->restaurant->uuid)->count());
    }

    public function test_the_clock_passing_midnight_delivers_too(): void
    {
        $this->createOrder(11)->assertCreated();
        $this->restaurant->current_time = '23:30:00';
        $this->restaurant->save();

        app(WorkService::class)->advanceTime($this->restaurant, 60);

        $this->assertEquals(5.0, $this->pile());
    }

    public function test_an_order_that_cannot_be_paid_for_is_tried_again_the_next_day(): void
    {
        $this->createOrder(11, 5000)->assertCreated();
        $this->advanceDay();

        $this->assertEquals(0.0, $this->pile());
        $this->assertEquals(1000, $this->bits());
        $this->assertTrue(Event::where('restaurant_uuid', $this->restaurant->uuid)->where('label', 'Supply order Flour run could not be paid for')->exists());

        $this->restaurant->refresh();
        $this->restaurant->addMoney(4000);
        $this->restaurant->save();
        $this->advanceDay();

        $this->assertEquals(5.0, $this->pile());
        $this->assertEquals(0, $this->bits());
    }

    //| Overview

    private function addTransaction(string $type, float $amount, string $at, string $title = 'Money'): void
    {
        $transaction = new Transaction();
        $transaction->restaurant_uuid = $this->restaurant->uuid;
        $transaction->type = $type;
        $transaction->title = $title;
        $transaction->amount = $amount;
        $transaction->occurred_at = Carbon::parse($at);
        $transaction->save();
    }

    private function overview(string $from, string $to): TestResponse
    {
        return $this->callApi('api.dnd.restaurant.finances.overview', ['from' => $from, 'to' => $to], 'getJson');
    }

    public function test_the_overview_groups_transactions_by_what_they_are(): void
    {
        $this->addTransaction(Transaction::TYPE_SERVICE, 80, '2026-03-02 22:00');
        $this->addTransaction(Transaction::TYPE_SERVICE, 20, '2026-03-04 22:00');
        $this->addTransaction(Transaction::TYPE_SUPPLY, -50, '2026-03-05 00:00');
        $this->addTransaction(Transaction::TYPE_MANUAL, 10, '2026-03-06 12:00');
        $this->addTransaction(Transaction::TYPE_MANUAL, -4, '2026-03-06 13:00');

        $data = $this->overview('2026-03-01', '2026-03-31')->assertOk()->json('data');
        $groups = collect($data['groups'])->keyBy('type');

        $this->assertEquals(['Restaurant income', 'Supply orders', 'Manual transactions'], array_column($data['groups'], 'title'));
        $this->assertEquals(100, $groups['service']['income']);
        $this->assertEquals(2, $groups['service']['count']);
        $this->assertEquals(50, $groups['supply']['expenses']);
        $this->assertEquals(-50, $groups['supply']['net']);
        $this->assertEquals(10, $groups['manual']['income']);
        $this->assertEquals(4, $groups['manual']['expenses']);
        $this->assertEquals(2, count($groups['manual']['transactions']));
        $this->assertEquals(110, $data['income']);
        $this->assertEquals(54, $data['expenses']);
        $this->assertEquals(56, $data['net']);
    }

    public function test_the_overview_counts_the_whole_of_both_dates_and_nothing_outside(): void
    {
        $this->addTransaction(Transaction::TYPE_SERVICE, 1, '2026-02-28 23:59');
        $this->addTransaction(Transaction::TYPE_SERVICE, 10, '2026-03-01 00:00');
        $this->addTransaction(Transaction::TYPE_SERVICE, 100, '2026-03-31 23:59');
        $this->addTransaction(Transaction::TYPE_SERVICE, 1000, '2026-04-01 00:00');

        $this->assertEquals(110, $this->overview('2026-03-01', '2026-03-31')->json('data.income'));
    }

    public function test_groups_without_transactions_are_left_out(): void
    {
        $this->addTransaction(Transaction::TYPE_MANUAL, 5, '2026-03-06 12:00');

        $groups = $this->overview('2026-03-01', '2026-03-31')->json('data.groups');

        $this->assertEquals(['manual'], array_column($groups, 'type'));
        $this->assertEquals([], $this->overview('2025-01-01', '2025-01-31')->json('data.groups'));
    }

    public function test_the_overview_leaves_other_restaurants_out(): void
    {
        $other = $this->createTestRestaurant($this->getAdminUser(), 'Other');
        $transaction = new Transaction();
        $transaction->restaurant_uuid = $other->uuid;
        $transaction->type = Transaction::TYPE_SERVICE;
        $transaction->title = 'Elsewhere';
        $transaction->amount = 500;
        $transaction->occurred_at = Carbon::parse('2026-03-06 12:00');
        $transaction->save();

        $this->assertEquals(0, $this->overview('2026-03-01', '2026-03-31')->json('data.income'));
    }

    public function test_the_overview_needs_a_valid_period(): void
    {
        $this->overview('2026-03-31', '2026-03-01')->assertBadRequest();
        $this->overview('nonsense', '2026-03-01')->assertBadRequest();
        $this->callApi('api.dnd.restaurant.finances.overview', [], 'getJson')->assertBadRequest();
    }

    public function test_players_can_see_the_overview(): void
    {
        $player = $this->getRandomUser(['dnd_restaurant.access']);
        $this->grantRestaurantAccess($this->restaurant, $player, RestaurantUser::ROLE_PLAYER);

        $this->callApi('api.dnd.restaurant.finances.overview', ['from' => '2026-03-01', 'to' => '2026-03-31'], 'getJson', [], $player)->assertOk();
    }
}
