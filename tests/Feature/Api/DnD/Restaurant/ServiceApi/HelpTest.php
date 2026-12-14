<?php

namespace Tests\Feature\Api\DnD\Restaurant\ServiceApi;

use App\Enum\DnD\Restaurant\WorkStation;
use App\Models\DnD\Restaurant\Employee;
use App\Models\DnD\Restaurant\OrderItem;
use App\Models\DnD\Restaurant\Recipe;
use App\Models\DnD\Restaurant\Restaurant;
use App\Models\DnD\Restaurant\ServedMeal;
use App\Models\DnD\Restaurant\Table;
use App\Models\DnD\Restaurant\Work;
use App\Service\DnD\Restaurant\OrderService;
use App\Service\DnD\Restaurant\ShiftService;
use Illuminate\Testing\TestResponse;
use Tests\Feature\AbstractFeatureTester;
use Tests\Traits\DnD\RestaurantTestHelper;

/**
 * Covers the employees in the serving area helping the waiters carry plates and the cleaners clean tables
 */
class HelpTest extends AbstractFeatureTester
{
    use RestaurantTestHelper;

    private Restaurant $restaurant;
    private Recipe $stew;
    private Table $table;
    private Employee $waiter;

    public function setUp(): void
    {
        parent::setUp();
        $this->restaurant = $this->createTestRestaurant($this->getAdminUser());
        app(ShiftService::class)->startService($this->restaurant, '12:00');
        $this->restaurant->refresh();

        $this->stew = $this->createTestRecipe($this->restaurant, 'Stew');
        $this->table = $this->createTestTable($this->restaurant, null, 6, 'Booth');
        $this->createTestCustomer($this->restaurant, $this->table, 'Bilbo', 1);
        $this->waiter = $this->assignTestWaiter($this->table, 'Sam');

        $this->callService('order.place', ['table_uuid' => $this->table->uuid,
            'items' => array_fill(0, 6, ['recipe_uuid' => $this->stew->uuid, 'customer_uuid' => null])])->assertCreated();
        $this->callService('time', ['advance' => 30])->assertOk();
    }

    private function callService(string $route, array $parameters = [], array $routeParameters = []): TestResponse
    {
        return $this->withHeaders(['Accept' => 'application/json'])->actingAs($this->getAdminUser())
            ->postJson(route('api.dnd.restaurant.service.' . $route, array_merge(['restaurant_uuid' => $this->restaurant->uuid], $routeParameters)), $parameters);
    }

    private function helper(int $capacity = 2, float $cleaning = 1): Employee
    {
        $helper = $this->createTestEmployee($this->restaurant, WorkStation::SERVING, 'Pippin', 1, $cleaning);
        $helper->capacity = $capacity;
        $helper->save();

        return $helper;
    }

    private function deliver(): void
    {
        $plate = new ServedMeal();
        $plate->restaurant_uuid = $this->restaurant->uuid;
        $plate->recipe_uuid = $this->stew->uuid;
        $plate->equipment = [];
        $plate->plated_at = now();
        $plate->save();
        $this->callService('plate.deliver', ['table_uuid' => $this->table->uuid], ['plate_uuid' => $plate->uuid])->assertOk();
    }

    private function servedCount(): int
    {
        return OrderItem::whereNotNull('served_at')->count();
    }

    public function test_employees_are_put_to_work_in_the_serving_area(): void
    {
        $helper = $this->helper();

        $this->callService('employee.assign', ['station' => 'prep'], ['employee_uuid' => $helper->uuid])->assertOk();
        $this->callService('employee.assign', ['station' => 'serving'], ['employee_uuid' => $helper->uuid])->assertOk();
        $this->assertEquals(['serving'], $helper->fresh()->stations);

        $this->callService('employee.assign', ['station' => 'prep', 'combine' => true], ['employee_uuid' => $helper->uuid])->assertStatus(400);
    }

    public function test_helpers_bring_the_plates_that_do_not_fit_on_the_trip_of_the_waiter(): void
    {
        $this->helper();
        foreach (range(1, 4) as $ignored) {
            $this->deliver();
        }

        $this->callService('time', ['advance' => OrderService::DELIVERY_MINUTES])->assertOk();

        $this->assertEquals(4, $this->servedCount());
    }

    public function test_helpers_only_bring_as_many_plates_as_they_carry(): void
    {
        $this->helper(1);
        foreach (range(1, 5) as $ignored) {
            $this->deliver();
        }

        $this->callService('time', ['advance' => OrderService::DELIVERY_MINUTES])->assertOk();
        $this->assertEquals(3, $this->servedCount());

        // The trip the waiter is left with has room, so it isn't helped with
        $this->callService('time', ['advance' => OrderService::DELIVERY_MINUTES])->assertOk();
        $this->assertEquals(4, $this->servedCount());

        $this->callService('time', ['advance' => OrderService::DELIVERY_MINUTES])->assertOk();
        $this->assertEquals(5, $this->servedCount());
    }

    public function test_helpers_leave_a_trip_the_waiter_has_room_on(): void
    {
        $helper = $this->helper();
        $this->deliver();

        $this->callService('time', ['advance' => 1])->assertOk();

        $this->assertEquals(0, Work::where('employee_uuid', $helper->uuid)->count());
        $this->assertEquals(0, $this->servedCount());
    }

    public function test_the_helpers_stop_when_they_leave_the_serving_area(): void
    {
        $helper = $this->helper();
        foreach (range(1, 4) as $ignored) {
            $this->deliver();
        }
        $this->callService('time', ['advance' => 1])->assertOk();
        $this->assertEquals(1, Work::where('employee_uuid', $helper->uuid)->whereNull('carrier_uuid')->count());

        $this->callService('employee.assign', [], ['employee_uuid' => $helper->uuid])->assertOk();

        $this->assertEquals(0, Work::where('employee_uuid', $helper->uuid)->count());
        $this->callService('time', ['advance' => OrderService::DELIVERY_MINUTES * 2])->assertOk();
        $this->assertEquals(4, $this->servedCount());
    }

    public function test_helpers_speed_up_the_cleaning_of_a_table_by_half_their_cleaning_skill(): void
    {
        $cleaner = $this->createTestEmployee($this->restaurant, WorkStation::TABLE_CLEANING, 'Cleo');
        $empty = $this->createTestTable($this->restaurant, null, 4, 'Window');
        $this->helper(2, 2);

        $this->callService('table.clean', ['employee_uuid' => $cleaner->uuid], ['table_uuid' => $empty->uuid])->assertOk();
        $this->callService('time', ['advance' => 4])->assertOk();

        $this->assertEquals(0, Work::where('table_uuid', $empty->uuid)->count());
        $this->assertNotNull($empty->fresh()->clean_bonus);
    }

    public function test_the_state_tells_who_helps_the_cleaner(): void
    {
        $cleaner = $this->createTestEmployee($this->restaurant, WorkStation::TABLE_CLEANING, 'Cleo');
        $empty = $this->createTestTable($this->restaurant, null, 4, 'Window');
        $helper = $this->helper(2, 2);

        $this->callService('table.clean', ['employee_uuid' => $cleaner->uuid], ['table_uuid' => $empty->uuid])->assertOk();

        $state = $this->withHeaders(['Accept' => 'application/json'])->actingAs($this->getAdminUser())
            ->get(route('api.dnd.restaurant.service.get', ['restaurant_uuid' => $this->restaurant->uuid]))->json('data');
        $this->assertEquals([$helper->uuid], $state['table_cleaning'][0]['helper_uuids']);
        $this->assertEquals('Helping Cleo to clean tables', collect($state['employees'])->firstWhere('uuid', $helper->uuid)['task']);
    }
}
