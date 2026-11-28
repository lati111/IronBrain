<?php

namespace Tests\Feature\Api\DnD\Restaurant\GuestlistApi;

use App\Models\DnD\Restaurant\Customer;
use App\Models\DnD\Restaurant\Guest;
use App\Models\DnD\Restaurant\GuestGroup;
use App\Models\DnD\Restaurant\Restaurant;
use Illuminate\Testing\TestResponse;
use Tests\Feature\AbstractFeatureTester;
use Tests\Traits\DnD\RestaurantTestHelper;

/**
 * Covers putting customers on the guestlist of a day, moving them between groups and editing their order
 */
class AddGuestTest extends AbstractFeatureTester
{
    use RestaurantTestHelper;

    private Restaurant $restaurant;
    private GuestGroup $group;
    private GuestGroup $tomorrow;
    private Customer $bilbo;

    public function setUp(): void
    {
        parent::setUp();
        $this->restaurant = $this->createTestRestaurant($this->getAdminUser());
        $this->group = $this->createGroup('1492-03-01');
        $this->tomorrow = $this->createGroup('1492-03-03');
        $this->bilbo = $this->createTestCustomer($this->restaurant, null, 'Bilbo Baggins');
    }

    private function createGroup(string $date): GuestGroup
    {
        $group = new GuestGroup();
        $group->restaurant_uuid = $this->restaurant->uuid;
        $group->date = $date;
        $group->save();

        return $group;
    }

    /** Posts to a guestlist route as the owner of the restaurant */
    private function postAsOwner(string $route, array $parameters = [], array $routeParameters = [], ?Restaurant $restaurant = null): TestResponse
    {
        return $this->actingAs($this->getAdminUser())->withHeaders(['Accept' => 'application/json'])->post(
            route('api.dnd.restaurant.guestlist.' . $route, ['restaurant_uuid' => ($restaurant ?? $this->restaurant)->uuid] + $routeParameters),
            $parameters
        );
    }

    public function test_customer_is_added_to_a_group(): void
    {
        $response = $this->postAsOwner('guest.add', ['customer_uuid' => $this->bilbo->uuid, 'group_uuid' => $this->group->uuid]);

        $response->assertCreated();
        $guest = Guest::where('uuid', $response->json('data.uuid'))->first();
        $this->assertEquals($this->group->uuid, $guest->group_uuid);
        $this->assertEquals($this->bilbo->uuid, $guest->customer_uuid);
        $this->assertEquals('1492-03-01', $guest->date->format('Y-m-d'));
        $this->assertEquals('Bilbo Baggins', $response->json('data.groups.0.guests.0.name'));
    }

    public function test_customer_is_added_to_the_shown_day_without_a_group(): void
    {
        $response = $this->postAsOwner('guest.add', ['customer_uuid' => $this->bilbo->uuid, 'date' => '1492-03-05']);

        $response->assertCreated();
        $guest = Guest::first();
        $this->assertNull($guest->group_uuid);
        $this->assertEquals('1492-03-05', $guest->date->format('Y-m-d'));
        $this->assertEquals('1492-03-05', $response->json('data.date'));
        $this->assertEquals('Bilbo Baggins', $response->json('data.unassigned.0.name'));
    }

    public function test_customer_on_the_list_of_that_day_cannot_be_added_again(): void
    {
        $this->postAsOwner('guest.add', ['customer_uuid' => $this->bilbo->uuid])->assertCreated();

        $this->postAsOwner('guest.add', ['customer_uuid' => $this->bilbo->uuid, 'group_uuid' => $this->group->uuid])->assertBadRequest();

        $this->assertEquals(1, Guest::count());
    }

    public function test_customer_can_be_on_the_lists_of_different_days(): void
    {
        $this->postAsOwner('guest.add', ['customer_uuid' => $this->bilbo->uuid])->assertCreated();

        $this->postAsOwner('guest.add', ['customer_uuid' => $this->bilbo->uuid, 'group_uuid' => $this->tomorrow->uuid])->assertCreated();

        $this->assertEquals(2, Guest::count());
    }

    public function test_either_a_customer_or_a_preset_is_needed(): void
    {
        $this->postAsOwner('guest.add')->assertBadRequest();
        $this->postAsOwner('guest.add', ['customer_uuid' => $this->bilbo->uuid, 'preset_uuid' => 'someone'])->assertBadRequest();
    }

    public function test_customer_of_another_restaurant_is_not_found(): void
    {
        $other = $this->createTestRestaurant($this->getRandomUser(), 'Someone else');
        $stranger = $this->createTestCustomer($other, null, 'Stranger');

        $this->postAsOwner('guest.add', ['customer_uuid' => $stranger->uuid])->assertNotFound();
    }

    public function test_group_of_another_restaurant_is_not_found(): void
    {
        $other = $this->createTestRestaurant($this->getRandomUser(), 'Someone else');
        $group = new GuestGroup();
        $group->restaurant_uuid = $other->uuid;
        $group->date = $other->date;
        $group->save();

        $this->postAsOwner('guest.add', ['customer_uuid' => $this->bilbo->uuid, 'group_uuid' => $group->uuid])->assertNotFound();
    }

    public function test_sidebar_lists_the_customers_of_the_restaurant(): void
    {
        $this->createTestCustomer($this->restaurant, null, 'Aragorn');
        $other = $this->createTestRestaurant($this->getRandomUser(), 'Someone else');
        $this->createTestCustomer($other, null, 'Stranger');

        $response = $this->postAsOwner('guest.add', ['customer_uuid' => $this->bilbo->uuid]);

        $this->assertEquals(['Aragorn', 'Bilbo Baggins'], array_column($response->json('data.customers'), 'name'));
    }

    public function test_order_is_edited_for_that_day_only(): void
    {
        $uuid = $this->postAsOwner('guest.add', ['customer_uuid' => $this->bilbo->uuid, 'group_uuid' => $this->group->uuid])->json('data.uuid');

        $response = $this->postAsOwner('guest.edit', [
            'budget'          => 30,
            'kitchen_preference' => 'always',
            'sales_preference' => 'mildly',
            'auto_order'      => [['type' => 'drink', 'categories' => ['Tea'], 'tags' => ['Fruity', 'fruity', 'sweet'], 'ingredients' => ['Mint, Honey'], 'budget' => 4]],
        ], ['guest_uuid' => $uuid]);

        $response->assertOk();
        $guest = Guest::first();
        $this->assertEquals(30, $guest->budget);
        $this->assertEquals('always', $guest->kitchen_preference);
        $this->assertEquals('mildly', $guest->sales_preference);
        $this->assertEquals(['fruity', 'sweet'], $guest->auto_order[0]['tags']);
        $this->assertEquals(['tea'], $guest->auto_order[0]['categories']);
        $this->assertEquals(['mint', 'honey'], $guest->auto_order[0]['ingredients']);
        $this->assertNull($this->bilbo->fresh()->budget);
        $this->assertEquals(30, $response->json('data.groups.0.guests.0.budget'));
    }

    public function test_tips_of_the_customer_are_edited_with_the_order(): void
    {
        $uuid = $this->postAsOwner('guest.add', ['customer_uuid' => $this->bilbo->uuid, 'group_uuid' => $this->group->uuid])->json('data.uuid');

        $response = $this->postAsOwner('guest.edit', ['tip_expectation' => 3, 'tip_rate' => 7.5, 'tip_cap' => 12], ['guest_uuid' => $uuid]);

        $response->assertOk();
        $customer = $this->bilbo->fresh();
        $this->assertEquals(3, $customer->tip_expectation);
        $this->assertEquals(7.5, $customer->tip_rate);
        $this->assertEquals(12, $customer->tip_cap);
    }

    public function test_tips_are_validated_when_a_guest_is_edited(): void
    {
        $uuid = $this->postAsOwner('guest.add', ['customer_uuid' => $this->bilbo->uuid, 'group_uuid' => $this->group->uuid])->json('data.uuid');

        $response = $this->postAsOwner('guest.edit', ['tip_expectation' => 9, 'tip_rate' => -1], ['guest_uuid' => $uuid]);

        $response->assertStatus(400);
    }

    public function test_option_without_recipe_or_type_is_rejected(): void
    {
        $uuid = $this->postAsOwner('guest.add', ['customer_uuid' => $this->bilbo->uuid])->json('data.uuid');

        $this->postAsOwner('guest.edit', ['auto_order' => [['budget' => 5]]], ['guest_uuid' => $uuid])->assertBadRequest();
        $this->postAsOwner('guest.edit', ['auto_order' => [['tags' => ['sweet']]]], ['guest_uuid' => $uuid])->assertBadRequest();
    }

    public function test_set_recipe_keeps_only_what_the_order_taker_may_swap(): void
    {
        $recipe = $this->createTestRecipe($this->restaurant);
        $uuid = $this->postAsOwner('guest.add', ['customer_uuid' => $this->bilbo->uuid])->json('data.uuid');

        $this->postAsOwner('guest.edit', ['auto_order' => [[
            'recipe_uuid' => $recipe->uuid, 'type' => 'drink', 'tags' => ['sweet'], 'budget' => 5, 'accepts_variants' => true, 'recommendation' => true,
        ]]], ['guest_uuid' => $uuid])->assertOk();

        $this->assertEquals(
            ['recipe_uuid' => $recipe->uuid, 'meal' => 'main', 'chance' => 100, 'accepts_substitutes' => false, 'accepts_variants' => true],
            Guest::first()->auto_order[0]
        );
    }

    public function test_option_meal_is_kept_and_validated(): void
    {
        $uuid = $this->postAsOwner('guest.add', ['customer_uuid' => $this->bilbo->uuid])->json('data.uuid');

        $this->postAsOwner('guest.edit', ['auto_order' => [['type' => 'drink', 'meal' => 'lunch']]], ['guest_uuid' => $uuid])->assertOk();
        $this->assertEquals('lunch', Guest::first()->auto_order[0]['meal']);

        $this->postAsOwner('guest.edit', ['auto_order' => [['type' => 'drink', 'meal' => 'brunch']]], ['guest_uuid' => $uuid])->assertBadRequest();
    }

    public function test_meal_budget_and_chance_are_kept_and_validated(): void
    {
        $uuid = $this->postAsOwner('guest.add', ['customer_uuid' => $this->bilbo->uuid])->json('data.uuid');

        $response = $this->postAsOwner('guest.edit', ['meals' => ['lunch' => ['chance' => 40, 'budget' => 12.5]]], ['guest_uuid' => $uuid])->assertOk();
        $this->assertEquals(['lunch' => ['chance' => 40, 'budget' => 12.5]], Guest::first()->meals);

        $meals = $response->json('data.unassigned.0.meals');
        $this->assertEquals(['chance' => 40, 'budget' => 12.5], $meals['lunch']);
        $this->assertEquals(['chance' => 0, 'budget' => null], $meals['extended']);

        $this->postAsOwner('guest.edit', ['meals' => ['lunch' => ['chance' => 101]]], ['guest_uuid' => $uuid])->assertBadRequest();
    }

    public function test_option_chance_is_kept_and_validated(): void
    {
        $uuid = $this->postAsOwner('guest.add', ['customer_uuid' => $this->bilbo->uuid])->json('data.uuid');

        $this->postAsOwner('guest.edit', ['auto_order' => [['type' => 'drink', 'chance' => 101]]], ['guest_uuid' => $uuid])->assertBadRequest();
        $this->postAsOwner('guest.edit', ['auto_order' => [['type' => 'drink', 'chance' => 40]]], ['guest_uuid' => $uuid])->assertOk();

        $this->assertEquals(40, Guest::first()->auto_order[0]['chance']);
    }

    public function test_recommendation_keeps_its_criteria(): void
    {
        $uuid = $this->postAsOwner('guest.add', ['customer_uuid' => $this->bilbo->uuid])->json('data.uuid');

        $this->postAsOwner('guest.edit', ['auto_order' => [['type' => 'drink', 'recommendation' => true, 'accepts_variants' => true]]], ['guest_uuid' => $uuid])->assertOk();

        $option = Guest::first()->auto_order[0];
        $this->assertTrue($option['recommendation']);
        $this->assertEquals('drink', $option['type']);
        $this->assertArrayNotHasKey('accepts_variants', $option);
    }

    public function test_recipe_of_another_restaurant_is_not_found(): void
    {
        $other = $this->createTestRestaurant($this->getRandomUser(), 'Someone else');
        $recipe = $this->createTestRecipe($other);
        $uuid = $this->postAsOwner('guest.add', ['customer_uuid' => $this->bilbo->uuid])->json('data.uuid');

        $this->postAsOwner('guest.edit', ['auto_order' => [['recipe_uuid' => $recipe->uuid]]], ['guest_uuid' => $uuid])->assertNotFound();
    }

    public function test_guest_is_moved_into_a_group_and_takes_its_day(): void
    {
        $uuid = $this->postAsOwner('guest.add', ['customer_uuid' => $this->bilbo->uuid])->json('data.uuid');

        $response = $this->postAsOwner('guest.move', ['group_uuid' => $this->tomorrow->uuid, 'date' => '1492-03-03'], ['guest_uuid' => $uuid]);

        $response->assertOk();
        $guest = Guest::first();
        $this->assertEquals($this->tomorrow->uuid, $guest->group_uuid);
        $this->assertEquals('1492-03-03', $guest->date->format('Y-m-d'));
        $this->assertEquals('Bilbo Baggins', $response->json('data.groups.0.guests.0.name'));
        $this->assertEquals([], $response->json('data.unassigned'));
    }

    public function test_guest_is_moved_out_of_its_group(): void
    {
        $uuid = $this->postAsOwner('guest.add', ['customer_uuid' => $this->bilbo->uuid, 'group_uuid' => $this->group->uuid])->json('data.uuid');

        $response = $this->postAsOwner('guest.move', [], ['guest_uuid' => $uuid]);

        $response->assertOk();
        $this->assertNull(Guest::first()->group_uuid);
        $this->assertCount(1, $response->json('data.unassigned'));
        $this->assertCount(0, $response->json('data.groups.0.guests'));
    }

    public function test_customer_keeps_their_order_for_the_next_time_they_are_listed(): void
    {
        $guest = $this->postAsOwner('guest.add', ['customer_uuid' => $this->bilbo->uuid, 'group_uuid' => $this->group->uuid])->json('data.uuid');
        $this->postAsOwner('guest.edit', ['budget' => 12, 'auto_order' => [['type' => 'dish', 'tags' => ['meat']]]], ['guest_uuid' => $guest])->assertOk();

        Guest::where('uuid', $guest)->delete();
        $again = $this->postAsOwner('guest.add', ['customer_uuid' => $this->bilbo->uuid, 'group_uuid' => $this->tomorrow->uuid]);

        $again->assertCreated();
        $listed = Guest::where('uuid', $again->json('data.uuid'))->first();
        $this->assertEquals(12.0, $listed->budget);
        $this->assertEquals(['meat'], $listed->auto_order[0]['tags']);
    }

    public function test_guest_is_removed_from_the_list_but_the_customer_stays(): void
    {
        $uuid = $this->postAsOwner('guest.add', ['customer_uuid' => $this->bilbo->uuid])->json('data.uuid');

        $this->postAsOwner('guest.delete', [], ['guest_uuid' => $uuid])->assertOk();

        $this->assertEquals(0, Guest::count());
        $this->assertNotNull($this->bilbo->fresh());
    }

    public function test_deleting_a_group_leaves_its_guests_without_a_group(): void
    {
        $this->postAsOwner('guest.add', ['customer_uuid' => $this->bilbo->uuid, 'group_uuid' => $this->group->uuid])->assertCreated();

        $response = $this->postAsOwner('group.delete', [], ['group_uuid' => $this->group->uuid]);

        $response->assertOk();
        $this->assertNull(Guest::first()->group_uuid);
        $this->assertCount(1, $response->json('data.unassigned'));
    }

    public function test_moving_a_group_to_another_day_takes_its_guests_along(): void
    {
        $this->postAsOwner('guest.add', ['customer_uuid' => $this->bilbo->uuid, 'group_uuid' => $this->group->uuid])->assertCreated();

        $this->postAsOwner('group.edit', ['date' => '1492-03-07'], ['group_uuid' => $this->group->uuid])->assertOk();

        $this->assertEquals('1492-03-07', Guest::first()->date->format('Y-m-d'));
    }

    public function test_deleting_a_customer_removes_them_from_the_guestlist(): void
    {
        $this->postAsOwner('guest.add', ['customer_uuid' => $this->bilbo->uuid])->assertCreated();

        $this->bilbo->delete();

        $this->assertEquals(0, Guest::count());
    }
}
