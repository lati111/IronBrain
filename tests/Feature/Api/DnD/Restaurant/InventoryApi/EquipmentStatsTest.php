<?php

namespace Tests\Feature\Api\DnD\Restaurant\InventoryApi;

use App\Models\DnD\Restaurant\Equipment;
use App\Models\DnD\Restaurant\Restaurant;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\AbstractApiFeatureTester;
use Tests\Traits\DnD\RestaurantTestHelper;

/** Covers the stats of equipment, which a variant can leave empty to take them from the equipment it is a variant of */
class EquipmentStatsTest extends AbstractApiFeatureTester
{
    use RestaurantTestHelper;

    private Restaurant $restaurant;
    private Equipment $pot;

    public function setUp(): void
    {
        parent::setUp();
        $this->restaurant = $this->createTestRestaurant($this->getAdminUser());

        $this->pot = $this->createTestEquipment($this->restaurant, 4, 'Pot');
        $this->pot->cleaning_time = 10;
        $this->pot->quality_bonus = 2;
        $this->pot->quality_multiplier = 0.1;
        $this->pot->save();
    }

    protected function getOperationType(): string
    {
        return 'POST';
    }

    protected function getRoute(): string
    {
        return route('api.dnd.restaurant.inventory.equipment.create', ['restaurant_uuid' => $this->restaurant->uuid]);
    }

    protected function getModel(): Equipment
    {
        return new Equipment();
    }

    private function send(string $route, array $parameters = []): TestResponse
    {
        return $this->getHttpClient($this->getOperationUser())->post($route, $parameters);
    }

    private function editRoute(Equipment $equipment): string
    {
        return route('api.dnd.restaurant.inventory.equipment.edit', [
            'restaurant_uuid' => $this->restaurant->uuid,
            'equipment_uuid'  => $equipment->uuid,
        ]);
    }

    private function createVariant(array $stats = []): Equipment
    {
        $response = $this->send($this->getRoute(), array_merge(['name' => 'Small pot', 'category' => 'cookware', 'parent_uuid' => $this->pot->uuid], $stats));
        $response->assertCreated();

        return Equipment::where('uuid', $response->json('data.uuid'))->first();
    }

    //| variants

    public function test_a_variant_without_stats_takes_those_of_its_base(): void
    {
        $variant = $this->createVariant();

        $this->assertNull($variant->size);
        $this->assertNull($variant->cleaning_time);
        $this->assertEquals(4, $variant->getSize());
        $this->assertEquals(10, $variant->getCleaningTime());
        $this->assertEquals(2, $variant->getQualityBonus());
        $this->assertEquals(0.1, $variant->getQualityMultiplier());
    }

    public function test_a_variant_overrides_the_stats_it_sets(): void
    {
        $variant = $this->createVariant(['size' => 2, 'quality_bonus' => 0]);

        $this->assertEquals(2, $variant->getSize());
        $this->assertEquals(0, $variant->getQualityBonus());
        $this->assertEquals(10, $variant->getCleaningTime());
    }

    public function test_a_variant_of_a_variant_takes_the_stats_further_up(): void
    {
        $variant = $this->createVariant(['cleaning_time' => 3]);
        $small = new Equipment();
        $small->restaurant_uuid = $this->restaurant->uuid;
        $small->parent_uuid = $variant->uuid;
        $small->name = 'Tiny pot';
        $small->category = $this->pot->category;
        $small->save();

        $this->assertEquals(3, $small->getCleaningTime());
        $this->assertEquals(4, $small->getSize());
    }

    public function test_the_inventory_lists_the_base_stats_of_a_variant(): void
    {
        $this->createVariant(['size' => 2]);

        $response = $this->send($this->editRoute($this->pot), ['name' => 'Pot']);

        $variant = collect($response->json('data.inventory.equipment'))->firstWhere('name', 'Small pot');
        $this->assertEquals(2, $variant['size']);
        $this->assertNull($variant['cleaning_time']);
        $this->assertEquals(10, $variant['base']['cleaning_time']);
        $this->assertEquals('Pot', $variant['base']['name']);
    }

    public function test_sending_a_stat_empty_clears_the_override(): void
    {
        $variant = $this->createVariant(['size' => 2]);

        $this->send($this->editRoute($variant), ['size' => null])->assertOk();

        $this->assertNull($variant->fresh()->size);
    }

    public function test_a_stat_that_is_left_out_is_kept(): void
    {
        $variant = $this->createVariant(['size' => 2]);

        $this->send($this->editRoute($variant), ['name' => 'Tiny pot'])->assertOk();

        $this->assertEquals(2, $variant->fresh()->size);
    }

    public function test_equipment_that_is_not_a_variant_needs_a_size_and_cleaning_time(): void
    {
        $this->send($this->getRoute(), ['name' => 'Lonely pot', 'category' => 'cookware', 'cleaning_time' => 5])->assertBadRequest();
        $this->send($this->getRoute(), ['name' => 'Lonely pot', 'category' => 'cookware', 'size' => 1])->assertBadRequest();
    }

    public function test_a_variant_cannot_become_a_base_without_stats(): void
    {
        $variant = $this->createVariant();

        $this->send($this->editRoute($variant), ['parent_uuid' => null])->assertBadRequest();
    }

    public function test_quality_stats_default_to_nothing_for_equipment_that_is_not_a_variant(): void
    {
        $response = $this->send($this->getRoute(), ['name' => 'Plain pot', 'category' => 'cookware', 'cleaning_time' => 5, 'size' => 1]);

        $response->assertCreated();
        $equipment = Equipment::where('uuid', $response->json('data.uuid'))->first();
        $this->assertSame(0, $equipment->quality_bonus);
        $this->assertSame(0.0, $equipment->quality_multiplier);
    }

    //| conversion rate

    private function createModifier(array $parameters = []): TestResponse
    {
        return $this->send($this->getRoute(), array_merge([
            'name' => 'Baking pot', 'category' => 'cooker_modifier', 'modifier_from' => 'stove', 'modifier_to' => 'oven',
            'cleaning_time' => 5, 'size' => 1,
        ], $parameters));
    }

    public function test_a_cooker_modifier_is_saved_with_its_conversion_rate(): void
    {
        $response = $this->createModifier(['conversion_rate' => 80]);

        $response->assertCreated();
        $this->assertEquals(80, Equipment::where('uuid', $response->json('data.uuid'))->first()->conversion_rate);
    }

    public function test_a_cooker_modifier_converts_nothing_by_default(): void
    {
        $response = $this->createModifier();

        $response->assertCreated();
        $this->assertEquals(100, Equipment::where('uuid', $response->json('data.uuid'))->first()->conversion_rate);
    }

    public function test_the_conversion_rate_is_a_percentage(): void
    {
        $this->createModifier(['conversion_rate' => 0])->assertBadRequest();
        $this->createModifier(['conversion_rate' => 101])->assertBadRequest();
        $this->createModifier(['conversion_rate' => 'fast'])->assertBadRequest();
    }

    public function test_other_equipment_does_not_keep_a_conversion_rate(): void
    {
        $response = $this->send($this->getRoute(), ['name' => 'Pan', 'category' => 'cookware', 'cleaning_time' => 5, 'size' => 1, 'conversion_rate' => 80]);

        $response->assertCreated();
        $this->assertNull(Equipment::where('uuid', $response->json('data.uuid'))->first()->conversion_rate);
    }
}
