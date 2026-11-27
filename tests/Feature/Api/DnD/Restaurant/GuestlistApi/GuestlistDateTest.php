<?php

namespace Tests\Feature\Api\DnD\Restaurant\GuestlistApi;

use App\Models\DnD\Restaurant\GuestGroup;
use App\Models\DnD\Restaurant\Restaurant;
use Illuminate\Testing\TestResponse;
use Tests\Feature\AbstractFeatureTester;
use Tests\Traits\DnD\RestaurantTestHelper;

class GuestlistDateTest extends AbstractFeatureTester
{
    use RestaurantTestHelper;

    private Restaurant $restaurant;
    private GuestGroup $tonight;
    private GuestGroup $tomorrow;

    public function setUp(): void
    {
        parent::setUp();
        $this->restaurant = $this->createTestRestaurant($this->getAdminUser());
        $this->tonight = $this->createGroup('1492-03-02');
        $this->tomorrow = $this->createGroup('1492-03-03');
    }

    private function createGroup(string $date): GuestGroup
    {
        $group = new GuestGroup();
        $group->restaurant_uuid = $this->restaurant->uuid;
        $group->date = $date;
        $group->save();

        return $group;
    }

    /** Calls a guestlist route as the owner of the restaurant */
    private function callGuestlist(string $route, string $method = 'get', array $parameters = [], array $routeParameters = []): TestResponse
    {
        $url = route('api.dnd.restaurant.guestlist.' . $route, ['restaurant_uuid' => $this->restaurant->uuid] + $routeParameters);
        $client = $this->actingAs($this->getAdminUser())->withHeaders(['Accept' => 'application/json']);

        return $method === 'get' ? $client->get($url . '?' . http_build_query($parameters)) : $client->$method($url, $parameters);
    }

    public function test_guestlist_shows_the_day_after_the_restaurants_day_by_default(): void
    {
        $response = $this->callGuestlist('get');

        $response->assertOk();
        $this->assertEquals('1492-03-02', $response->json('data.date'));
        $this->assertEquals([$this->tonight->uuid], array_column($response->json('data.groups'), 'uuid'));
    }

    public function test_guestlist_shows_the_requested_day(): void
    {
        $response = $this->callGuestlist('get', 'get', ['date' => '1492-03-03']);

        $this->assertEquals('1492-03-03', $response->json('data.date'));
        $this->assertEquals([$this->tomorrow->uuid], array_column($response->json('data.groups'), 'uuid'));
    }

    public function test_day_without_groups_is_empty(): void
    {
        $response = $this->callGuestlist('get', 'get', ['date' => '1492-04-01']);

        $this->assertEquals([], $response->json('data.groups'));
    }

    public function test_invalid_day_falls_back_to_the_day_after_the_restaurants_day(): void
    {
        $response = $this->callGuestlist('get', 'get', ['date' => 'someday']);

        $this->assertEquals('1492-03-02', $response->json('data.date'));
    }

    public function test_group_can_be_moved_to_another_day(): void
    {
        $response = $this->callGuestlist('group.edit', 'post', ['date' => '1492-03-05'], ['group_uuid' => $this->tonight->uuid]);

        $response->assertOk();
        $this->assertEquals('1492-03-05', $this->tonight->fresh()->date->format('Y-m-d'));
        $this->assertEquals('1492-03-05', $response->json('data.date'));
    }

    public function test_editing_a_group_keeps_its_day_when_none_is_given(): void
    {
        $this->callGuestlist('group.edit', 'post', ['phase' => 'afternoon'], ['group_uuid' => $this->tomorrow->uuid])->assertOk();

        $this->assertEquals('1492-03-03', $this->tomorrow->fresh()->date->format('Y-m-d'));
    }

    public function test_other_changes_answer_with_the_shown_day(): void
    {
        $response = $this->callGuestlist('group.delete', 'post', ['date' => '1492-03-03'], ['group_uuid' => $this->tomorrow->uuid]);

        $this->assertEquals('1492-03-03', $response->json('data.date'));
        $this->assertEquals([], $response->json('data.groups'));
    }
}
