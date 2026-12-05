<?php

namespace Tests\Feature\Api\DnD\Restaurant\InventoryApi;

use App\Enum\DnD\Restaurant\CookerType;
use App\Models\DnD\Restaurant\Cooker;
use App\Models\DnD\Restaurant\Equipment;
use App\Models\DnD\Restaurant\Restaurant;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\AbstractApiFeatureTester;
use Tests\Traits\DnD\RestaurantTestHelper;

/** Covers creating, editing and deleting cookers, and the cooker modifiers that go with them */
class CookerTest extends AbstractApiFeatureTester
{
    use RestaurantTestHelper;

    private Restaurant $restaurant;

    public function setUp(): void
    {
        parent::setUp();
        $this->restaurant = $this->createTestRestaurant($this->getAdminUser());
    }

    protected function getOperationType(): string
    {
        return 'POST';
    }

    protected function getRoute(): string
    {
        return route('api.dnd.restaurant.inventory.cooker.create', ['restaurant_uuid' => $this->restaurant->uuid]);
    }

    protected function getModel(): Cooker
    {
        return new Cooker();
    }

    private function send(string $route, array $parameters = []): TestResponse
    {
        return $this->getHttpClient($this->getOperationUser())->post($route, $parameters);
    }

    private function cookerRoute(string $action, Cooker $cooker): string
    {
        return route('api.dnd.restaurant.inventory.cooker.' . $action, [
            'restaurant_uuid' => $this->restaurant->uuid,
            'cooker_uuid'     => $cooker->uuid,
        ]);
    }

    //| creating

    public function test_a_cooker_is_created_and_listed(): void
    {
        $response = $this->send($this->getRoute(), [
            'name' => 'Brick oven', 'type' => 'oven', 'multiplier' => 1.5, 'quality_bonus' => 2, 'quality_multiplier' => 0.1, 'amount' => 2,
        ]);

        $response->assertCreated();
        $cooker = Cooker::where('uuid', $response->json('data.uuid'))->first();
        $this->assertSame(CookerType::OVEN, $cooker->type);
        $this->assertEquals(2, $cooker->amount);
        $this->assertEquals(1.5, $cooker->multiplier);
        $this->assertEquals('Oven', $response->json('data.inventory.cookers.0.type_label'));
    }

    public function test_a_cooker_needs_a_known_type(): void
    {
        $this->send($this->getRoute(), ['name' => 'Spaceship', 'type' => 'spaceship', 'multiplier' => 1])->assertBadRequest();
        $this->send($this->getRoute(), ['name' => 'Stove', 'multiplier' => 1])->assertBadRequest();
    }

    //| editing and deleting

    public function test_a_cooker_is_edited(): void
    {
        $cooker = $this->createTestCooker($this->restaurant);

        $this->send($this->cookerRoute('edit', $cooker), ['name' => 'Big stove', 'type' => 'grill', 'amount' => 3, 'multiplier' => 2])->assertOk();

        $cooker->refresh();
        $this->assertEquals('Big stove', $cooker->name);
        $this->assertSame(CookerType::GRILL, $cooker->type);
        $this->assertEquals(3, $cooker->amount);
    }

    public function test_a_cooker_is_deleted(): void
    {
        $cooker = $this->createTestCooker($this->restaurant);

        $this->send($this->cookerRoute('delete', $cooker))->assertOk();

        $this->assertFalse(Cooker::where('uuid', $cooker->uuid)->exists());
    }

    public function test_a_cooker_of_another_restaurant_is_not_found(): void
    {
        $other = $this->createTestCooker($this->createTestRestaurant($this->getAdminUser(), 'Other'));

        $response = $this->send($this->cookerRoute('delete', $other));

        $response->assertNotFound();
        $this->assertApiMessage('Cooker not found', $response);
    }

    //| cooker modifiers

    public function test_a_cooker_modifier_is_saved_with_its_types(): void
    {
        $response = $this->send(route('api.dnd.restaurant.inventory.equipment.create', ['restaurant_uuid' => $this->restaurant->uuid]), [
            'name' => 'Baking pot', 'category' => 'cooker_modifier', 'modifier_from' => 'stove', 'modifier_to' => 'oven',
            'cleaning_time' => 5, 'size' => 1,
        ]);

        $response->assertCreated();
        $modifier = Equipment::where('uuid', $response->json('data.uuid'))->first();
        $this->assertSame(CookerType::STOVE, $modifier->modifier_from);
        $this->assertSame(CookerType::OVEN, $modifier->modifier_to);
    }

    public function test_a_cooker_modifier_needs_both_types(): void
    {
        $this->send(route('api.dnd.restaurant.inventory.equipment.create', ['restaurant_uuid' => $this->restaurant->uuid]), [
            'name' => 'Baking pot', 'category' => 'cooker_modifier', 'modifier_from' => 'stove',
            'cleaning_time' => 5, 'size' => 1,
        ])->assertBadRequest();
    }

    public function test_other_equipment_does_not_keep_modifier_types(): void
    {
        $response = $this->send(route('api.dnd.restaurant.inventory.equipment.create', ['restaurant_uuid' => $this->restaurant->uuid]), [
            'name' => 'Pot', 'category' => 'cookware', 'modifier_from' => 'stove', 'modifier_to' => 'oven',
            'cleaning_time' => 5, 'size' => 1,
        ]);

        $response->assertCreated();
        $pot = Equipment::where('uuid', $response->json('data.uuid'))->first();
        $this->assertNull($pot->modifier_from);
        $this->assertNull($pot->modifier_to);
    }
}
