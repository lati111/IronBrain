<?php

namespace Tests\Feature\Api\DnD\Restaurant\GuestlistApi;

use App\Models\DnD\Restaurant\GuestPreset;
use App\Models\DnD\Restaurant\Restaurant;
use Tests\Feature\Api\AbstractApiFeatureTester;
use Tests\Interfaces\Operations\PostOperationInterface;
use Tests\Traits\DnD\RestaurantTestHelper;
use Tests\Traits\Operations\PostSaveOperation;
use Tests\Traits\ValidationTests;

class CreatePresetTest extends AbstractApiFeatureTester implements PostOperationInterface
{
    use PostSaveOperation, ValidationTests, RestaurantTestHelper;

    private Restaurant $restaurant;

    public function setUp(): void
    {
        parent::setUp();
        $this->restaurant = $this->createTestRestaurant($this->getAdminUser());
    }

    protected function getRoute(): string
    {
        return route('api.dnd.restaurant.guestlist.preset.create', ['restaurant_uuid' => $this->restaurant->uuid]);
    }

    protected function getModel(): GuestPreset
    {
        return new GuestPreset();
    }

    function getPostParameters(array $overwrites = []): array
    {
        return array_merge([
            'name'            => 'Thirsty villager',
            'tip_expectation' => 2,
            'tip_rate'        => 5,
            'tip_cap'         => 10,
            'budget'          => 15,
            'kitchen_preference' => 'always',
            'sales_preference' => 'greatly',
            'auto_order'      => [['type' => 'drink', 'categories' => ['tea'], 'tags' => ['fruity'], 'budget' => 4]],
        ], $overwrites);
    }

    //| validation tests

    public function test_name_validation(): void
    {
        $this->assertRequiredValidation('name');
        $this->assertMaxValidation('string', 'name', 64);
    }

    //| save tests

    public function test_preset_is_saved_with_its_order(): void
    {
        $response = $this->getHttpClient($this->getOperationUser())->post($this->getRoute(), $this->getPostParameters());

        $response->assertCreated();
        $preset = GuestPreset::where('uuid', $response->json('data.uuid'))->first();
        $this->assertEquals($this->restaurant->uuid, $preset->restaurant_uuid);
        $this->assertEquals(15, $preset->budget);
        $this->assertEquals('always', $preset->kitchen_preference);
        $this->assertEquals('greatly', $preset->sales_preference);
        $this->assertEquals(['tea'], $preset->auto_order[0]['categories']);
        $this->assertEquals('Thirsty villager', $response->json('data.presets.0.name'));
    }

    public function test_option_without_recipe_or_criteria_is_rejected(): void
    {
        $response = $this->getHttpClient($this->getOperationUser())
            ->post($this->getRoute(), $this->getPostParameters(['auto_order' => [['budget' => 5]]]));

        $response->assertBadRequest();
        $this->assertEquals(0, GuestPreset::count());
    }
}
