<?php

namespace Tests\Feature\Api\DnD\Restaurant\ServiceApi;

use App\Enum\DnD\Restaurant\WorkStation;
use App\Models\DnD\Restaurant\Employee;
use App\Models\DnD\Restaurant\Restaurant;
use App\Models\DnD\Restaurant\Table;
use App\Models\DnD\Restaurant\Work;
use App\Service\DnD\Restaurant\FloorService;
use App\Service\DnD\Restaurant\ShiftService;
use Illuminate\Testing\TestResponse;
use Tests\Feature\AbstractFeatureTester;
use Tests\Traits\DnD\RestaurantTestHelper;

/**
 * Covers employees cleaning the tables of the floor, which takes 2 minutes per seat at normal speed
 */
class TableCleaningTest extends AbstractFeatureTester
{
    use RestaurantTestHelper;

    private Restaurant $restaurant;
    private Table $table;
    private Employee $cleaner;

    public function setUp(): void
    {
        parent::setUp();
        $this->restaurant = $this->createTestRestaurant($this->getAdminUser());
        app(ShiftService::class)->startService($this->restaurant, '12:00');
        $this->restaurant->refresh();

        $this->table = $this->createTestTable($this->restaurant, null, 4, 'Window');
        $this->cleaner = $this->createTestEmployee($this->restaurant, WorkStation::TABLE_CLEANING, 'Cleo');
    }

    private function callService(string $route, array $parameters = [], array $routeParameters = []): TestResponse
    {
        return $this->withHeaders(['Accept' => 'application/json'])->actingAs($this->getAdminUser())
            ->postJson(route('api.dnd.restaurant.service.' . $route, array_merge(['restaurant_uuid' => $this->restaurant->uuid], $routeParameters)), $parameters);
    }

    private function clean(?Table $table = null, ?Employee $cleaner = null): TestResponse
    {
        return $this->callService('table.clean', ['employee_uuid' => ($cleaner ?? $this->cleaner)->uuid], ['table_uuid' => ($table ?? $this->table)->uuid]);
    }

    private function advance(int $minutes): TestResponse
    {
        return $this->callService('time', ['advance' => $minutes])->assertOk();
    }

    public function test_table_cleaning_is_exclusive(): void
    {
        $this->callService('employee.assign', ['station' => 'prep', 'combine' => true], ['employee_uuid' => $this->cleaner->uuid])->assertStatus(400);
        $this->assertEquals(['table_cleaning'], $this->cleaner->fresh()->stations);

        $this->callService('employee.assign', ['station' => 'prep'], ['employee_uuid' => $this->cleaner->uuid])->assertOk();
        $this->callService('employee.assign', ['station' => 'table_cleaning', 'combine' => true], ['employee_uuid' => $this->cleaner->uuid])->assertStatus(400);
        $this->assertEquals(['prep'], $this->cleaner->fresh()->stations);
    }

    public function test_cleaning_takes_two_minutes_per_seat(): void
    {
        $response = $this->clean()->assertOk();
        $this->assertEquals([8], array_column($response->json('data.table_cleaning'), 'minutes_left'));

        $this->advance(7);
        $this->assertNull($this->table->fresh()->clean_bonus);

        $response = $this->advance(1);
        $this->assertEquals(0.5, $this->table->fresh()->clean_bonus);
        $this->assertEquals([], $response->json('data.table_cleaning'));
    }

    public function test_cleaning_skill_speeds_up_the_cleaning(): void
    {
        $expert = $this->createTestEmployee($this->restaurant, WorkStation::TABLE_CLEANING, 'Expert', 1, 2);
        $this->clean(null, $expert)->assertOk();

        $this->advance(4);
        $this->assertEquals(1.0, $this->table->fresh()->clean_bonus);
    }

    public function test_tables_are_cleaned_in_the_order_they_were_queued(): void
    {
        $other = $this->createTestTable($this->restaurant, null, 2, 'Corner');
        $this->clean()->assertOk();
        $this->clean($other)->assertOk();

        $this->advance(8);
        $this->assertEquals(0.5, $this->table->fresh()->clean_bonus);
        $this->assertNull($other->fresh()->clean_bonus);

        $this->advance(4);
        $this->assertEquals(0.5, $other->fresh()->clean_bonus);
    }

    public function test_a_table_with_customers_cannot_be_cleaned(): void
    {
        $this->createTestCustomer($this->restaurant, $this->table);

        $this->clean()->assertStatus(400);
        $this->assertEquals(0, Work::where('table_uuid', $this->table->uuid)->count());
    }

    public function test_a_table_can_only_be_queued_once(): void
    {
        $this->clean()->assertOk();
        $this->clean()->assertStatus(400);
    }

    public function test_only_employees_working_in_the_area_can_clean_tables(): void
    {
        $waiter = $this->createTestEmployee($this->restaurant, WorkStation::PREP, 'Pat');

        $this->clean(null, $waiter)->assertStatus(400);
    }

    public function test_seating_a_customer_cancels_the_cleaning(): void
    {
        $this->clean()->assertOk();
        $this->advance(4);

        $customer = $this->createTestCustomer($this->restaurant);
        app(FloorService::class)->seatCustomer($customer, $this->table, 1);

        $this->assertEquals(0, Work::where('table_uuid', $this->table->uuid)->count());
        $this->advance(10);
        $this->assertNull($this->table->fresh()->clean_bonus);
    }

    public function test_seating_a_group_consumes_the_clean_status(): void
    {
        $this->clean()->assertOk();
        $this->advance(8);

        $first = $this->createTestCustomer($this->restaurant, null, 'First');
        $second = $this->createTestCustomer($this->restaurant, null, 'Second');
        app(FloorService::class)->seatCustomer($first, $this->table, 1);
        app(FloorService::class)->seatCustomer($second, $this->table, 2);

        $this->assertNull($this->table->fresh()->clean_bonus);
        $this->assertEquals(0.5, $first->fresh()->clean_bonus);
        $this->assertEquals(0.5, $second->fresh()->clean_bonus);
    }

    public function test_an_idle_table_cleaner_washes_the_dirty_equipment(): void
    {
        $cup = $this->createTestEquipment($this->restaurant, 1, 'Cup', false);
        $this->ownEquipment($this->restaurant, $cup, 4);
        $cup->amount_dirty = 2;
        $cup->save();

        $this->callService('equipment.clean', ['amount' => 2], ['equipment_uuid' => $cup->uuid])->assertOk();
        $this->advance(10);

        $this->assertEquals(0, $cup->fresh()->amount_dirty);
    }

    public function test_leaving_the_area_drops_the_queue(): void
    {
        $this->clean()->assertOk();
        $this->callService('employee.assign', ['station' => 'prep'], ['employee_uuid' => $this->cleaner->uuid])->assertOk();

        $this->assertEquals(0, Work::where('table_uuid', $this->table->uuid)->count());
    }
}
