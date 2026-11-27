<?php

namespace Tests\Feature\Api\DnD\Restaurant\GuestlistApi;

use App\Models\DnD\Restaurant\Guest;
use App\Models\DnD\Restaurant\GuestGroup;
use App\Models\DnD\Restaurant\GuestPreset;
use App\Models\DnD\Restaurant\Restaurant;
use Tests\Feature\AbstractFeatureTester;
use Tests\Traits\DnD\RestaurantTestHelper;

class FillDayTest extends AbstractFeatureTester
{
    use RestaurantTestHelper;

    private Restaurant $restaurant;

    public function setUp(): void
    {
        parent::setUp();
        $this->restaurant = $this->createTestRestaurant($this->getAdminUser());
    }

    /** Posts to the API as the owner of the restaurant */
    private function postAsOwner(string $route, array $parameters = [])
    {
        return $this->actingAs($this->getAdminUser())->withHeaders(['Accept' => 'application/json'])->post(
            route($route, ['restaurant_uuid' => $this->restaurant->uuid]),
            $parameters
        );
    }

    /** Saves a random guest preset */
    private function createPreset(string $name, int $rarity = 5, ?array $phases = null): GuestPreset
    {
        $preset = new GuestPreset();
        $preset->restaurant_uuid = $this->restaurant->uuid;
        $preset->name = $name;
        $preset->rarity = $rarity;
        $preset->phases = $phases;
        $preset->save();

        return $preset;
    }

    public function test_preset_phases_and_rarity_are_kept_and_validated(): void
    {
        $response = $this->postAsOwner('api.dnd.restaurant.guestlist.preset.create', ['name' => 'Early bird', 'phases' => ['opening', 'morning'], 'rarity' => 8]);

        $response->assertCreated();
        $preset = GuestPreset::first();
        $this->assertEquals(['opening', 'morning'], $preset->phases);
        $this->assertEquals(8, $preset->rarity);

        $this->postAsOwner('api.dnd.restaurant.guestlist.preset.create', ['name' => 'Bad', 'rarity' => 11])->assertBadRequest();
        $this->postAsOwner('api.dnd.restaurant.guestlist.preset.create', ['name' => 'Bad', 'rarity' => 0])->assertBadRequest();
        $this->postAsOwner('api.dnd.restaurant.guestlist.preset.create', ['name' => 'Bad', 'phases' => ['midnight']])->assertBadRequest();
    }

    public function test_preset_in_every_phase_has_no_limit(): void
    {
        $this->postAsOwner('api.dnd.restaurant.guestlist.preset.create', ['name' => 'Anytime', 'phases' => ['opening', 'morning', 'lunch_rush', 'afternoon']])->assertCreated();

        $this->assertNull(GuestPreset::first()->phases);
    }

    public function test_preset_is_described_with_every_phase_and_the_default_rarity(): void
    {
        $this->createPreset('Anytime');

        $preset = $this->postAsOwner('api.dnd.restaurant.guestlist.fill.suggest', ['ranges' => ['opening' => ['min' => 0, 'max' => 0]]])->json('data.presets.0');

        $this->assertEquals(['opening', 'morning', 'lunch_rush', 'afternoon'], $preset['phases']);
        $this->assertEquals(5, $preset['rarity']);
    }

    public function test_suggestion_has_a_number_of_customers_within_the_range(): void
    {
        $this->createPreset('Villager');

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $suggestion = $this->postAsOwner('api.dnd.restaurant.guestlist.fill.suggest', ['ranges' => ['morning' => ['min' => 3, 'max' => 5]]])->assertOk()->json('data.suggestion');

            $customers = array_sum(array_column($suggestion, 'quantity'));
            $this->assertGreaterThanOrEqual(3, $customers);
            $this->assertLessThanOrEqual(5, $customers);
            $this->assertEquals(['morning'], array_values(array_unique(array_column($suggestion, 'phase'))));
        }
    }

    public function test_suggestion_only_uses_presets_that_can_be_in_the_phase(): void
    {
        $this->createPreset('Early bird', 5, ['opening']);
        $afternoon = $this->createPreset('Afternoon tea', 5, ['afternoon']);

        $suggestion = $this->postAsOwner('api.dnd.restaurant.guestlist.fill.suggest', ['ranges' => ['afternoon' => ['min' => 8, 'max' => 8]]])->json('data.suggestion');

        $this->assertEquals([$afternoon->uuid], array_values(array_unique(array_column($suggestion, 'preset_uuid'))));
        $this->assertEquals(8, array_sum(array_column($suggestion, 'quantity')));
    }

    public function test_suggestion_is_empty_when_no_preset_fits(): void
    {
        $this->createPreset('Early bird', 5, ['opening']);

        $suggestion = $this->postAsOwner('api.dnd.restaurant.guestlist.fill.suggest', ['ranges' => ['afternoon' => ['min' => 4, 'max' => 4]]])->json('data.suggestion');

        $this->assertEquals([], $suggestion);
    }

    public function test_rarer_presets_are_suggested_less_often(): void
    {
        $common = $this->createPreset('Common', 1);
        $rare = $this->createPreset('Rare', 10);

        $suggestion = $this->postAsOwner('api.dnd.restaurant.guestlist.fill.suggest', ['ranges' => ['opening' => ['min' => 100, 'max' => 100]]])->json('data.suggestion');

        $count = fn (string $uuid) => array_sum(array_column(array_filter($suggestion, fn (array $entry) => $entry['preset_uuid'] === $uuid), 'quantity'));
        $this->assertEquals(100, $count($common->uuid) + $count($rare->uuid));
        $this->assertGreaterThan($count($rare->uuid), $count($common->uuid));
    }

    public function test_suggestion_does_not_add_guests(): void
    {
        $this->createPreset('Villager');

        $this->postAsOwner('api.dnd.restaurant.guestlist.fill.suggest', ['ranges' => ['opening' => ['min' => 2, 'max' => 2]]])->assertOk();

        $this->assertEquals(0, Guest::count());
    }

    public function test_range_is_validated(): void
    {
        $this->postAsOwner('api.dnd.restaurant.guestlist.fill.suggest', ['ranges' => ['opening' => ['min' => 5, 'max' => 2]]])->assertBadRequest();
        $this->postAsOwner('api.dnd.restaurant.guestlist.fill.suggest', ['ranges' => ['opening' => ['min' => -1, 'max' => 2]]])->assertBadRequest();
        $this->postAsOwner('api.dnd.restaurant.guestlist.fill.suggest', [])->assertBadRequest();
    }

    public function test_confirmed_guests_are_added_with_groups_for_several_customers(): void
    {
        $preset = $this->createPreset('Villager');

        $response = $this->postAsOwner('api.dnd.restaurant.guestlist.fill', ['date' => '2030-01-01', 'entries' => [
            ['preset_uuid' => $preset->uuid, 'phase' => 'morning', 'quantity' => 1],
            ['preset_uuid' => $preset->uuid, 'phase' => 'afternoon', 'quantity' => 3],
        ]]);

        $response->assertCreated();
        $this->assertEquals(2, Guest::count());
        $this->assertEquals(1, GuestGroup::count());

        $single = Guest::where('phase', 'morning')->first();
        $this->assertNull($single->group_uuid);
        $this->assertEquals('2030-01-01', $single->date->format('Y-m-d'));

        $group = Guest::where('phase', 'afternoon')->first();
        $this->assertEquals(3, $group->quantity);
        $this->assertEquals('afternoon', $group->Group->phase);
    }

    public function test_confirmed_guests_are_validated(): void
    {
        $preset = $this->createPreset('Villager');

        $this->postAsOwner('api.dnd.restaurant.guestlist.fill', ['entries' => [['preset_uuid' => $preset->uuid, 'phase' => 'midnight', 'quantity' => 1]]])->assertBadRequest();
        $this->postAsOwner('api.dnd.restaurant.guestlist.fill', ['entries' => [['preset_uuid' => $preset->uuid, 'phase' => 'morning', 'quantity' => 0]]])->assertBadRequest();
        $this->postAsOwner('api.dnd.restaurant.guestlist.fill', ['entries' => []])->assertBadRequest();
        $this->assertEquals(0, Guest::count());
    }

    public function test_preset_of_another_restaurant_is_not_added(): void
    {
        $other = $this->createTestRestaurant($this->getRandomUser(), 'Someone else');
        $preset = new GuestPreset();
        $preset->restaurant_uuid = $other->uuid;
        $preset->name = 'Stranger';
        $preset->save();

        $this->postAsOwner('api.dnd.restaurant.guestlist.fill', ['entries' => [['preset_uuid' => $preset->uuid, 'phase' => 'morning', 'quantity' => 1]]])->assertNotFound();
        $this->assertEquals(0, Guest::count());
    }
}
