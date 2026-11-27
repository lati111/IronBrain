<?php

namespace Tests\Feature\Api\DnD\Restaurant\GuestlistApi;

use App\Models\DnD\Restaurant\GuestGroup;
use App\Models\DnD\Restaurant\Restaurant;
use Tests\Feature\Api\AbstractApiFeatureTester;
use Tests\Interfaces\Operations\PostOperationInterface;
use Tests\Traits\DnD\RestaurantTestHelper;
use Tests\Traits\Operations\PostSaveOperation;
use Tests\Traits\ValidationTests;

class CreateGroupTest extends AbstractApiFeatureTester implements PostOperationInterface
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
        return route('api.dnd.restaurant.guestlist.group.create', ['restaurant_uuid' => $this->restaurant->uuid]);
    }

    protected function getModel(): GuestGroup
    {
        return new GuestGroup();
    }

    function getPostParameters(array $overwrites = []): array
    {
        return array_merge([
            'phase' => 'lunch_rush',
        ], $overwrites);
    }

    //| validation tests

    public function test_phase_validation(): void
    {
        $response = $this->getHttpClient($this->getOperationUser())
            ->post($this->getRoute(), $this->getPostParameters(['phase' => 'evening']));

        $this->assertBadRequest($response, 'in');
    }

    //| save tests

    public function test_group_is_created_in_its_phase(): void
    {
        $response = $this->getHttpClient($this->getOperationUser())->post($this->getRoute(), $this->getPostParameters());

        $response->assertCreated();
        $group = GuestGroup::where('uuid', $response->json('data.uuid'))->first();
        $this->assertEquals($this->restaurant->uuid, $group->restaurant_uuid);
        $this->assertEquals('lunch_rush', $group->phase);
        $this->assertCount(1, $response->json('data.groups'));
    }

    public function test_group_defaults_to_the_day_after_the_restaurants_day(): void
    {
        $response = $this->getHttpClient($this->getOperationUser())->post($this->getRoute(), $this->getPostParameters());

        $this->assertEquals('1492-03-02', GuestGroup::where('uuid', $response->json('data.uuid'))->first()->date->format('Y-m-d'));
    }

    public function test_group_is_created_on_the_given_day(): void
    {
        $response = $this->getHttpClient($this->getOperationUser())->post($this->getRoute(), $this->getPostParameters(['date' => '1492-03-09']));

        $response->assertCreated();
        $this->assertEquals('1492-03-09', GuestGroup::where('uuid', $response->json('data.uuid'))->first()->date->format('Y-m-d'));
        $this->assertEquals('1492-03-09', $response->json('data.date'));
        $this->assertCount(1, $response->json('data.groups'));
    }

    public function test_date_validation(): void
    {
        $response = $this->getHttpClient($this->getOperationUser())->post($this->getRoute(), $this->getPostParameters(['date' => 'tomorrow']));

        $this->assertBadRequest($response, 'date_format');
    }

    public function test_restaurant_without_access_is_not_found(): void
    {
        $restaurant = $this->createTestRestaurant($this->getRandomUser(), 'Someone else');

        $response = $this->getHttpClient($this->getOperationUser())->post(
            route('api.dnd.restaurant.guestlist.group.create', ['restaurant_uuid' => $restaurant->uuid]),
            $this->getPostParameters()
        );

        $response->assertNotFound();
    }
}
