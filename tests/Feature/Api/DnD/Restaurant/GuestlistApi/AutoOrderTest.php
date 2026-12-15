<?php

namespace Tests\Feature\Api\DnD\Restaurant\GuestlistApi;

use App\Enum\DnD\Restaurant\KitchenPreference;
use App\Enum\DnD\Restaurant\MenuPreference;
use App\Enum\DnD\Restaurant\SalesPreference;
use App\Models\DnD\Restaurant\Customer;
use App\Models\DnD\Restaurant\Ingredient;
use App\Models\DnD\Restaurant\Meal;
use App\Models\DnD\Restaurant\Order;
use App\Models\DnD\Restaurant\OrderItem;
use App\Models\DnD\Restaurant\Recipe;
use App\Models\DnD\Restaurant\RecipeIngredient;
use App\Models\DnD\Restaurant\Restaurant;
use App\Models\DnD\Restaurant\Sale;
use App\Models\DnD\Restaurant\ServiceHistory;
use App\Models\DnD\Restaurant\Table;
use App\Service\DnD\Restaurant\AutoOrderService;
use App\Service\DnD\Restaurant\OrderService;
use App\Service\DnD\Restaurant\SatisfactionService;
use App\Service\DnD\Restaurant\WorkQueueService;
use InvalidArgumentException;
use Tests\Feature\AbstractFeatureTester;
use Tests\Traits\DnD\RestaurantTestHelper;

class AutoOrderTest extends AbstractFeatureTester
{
    use RestaurantTestHelper;

    private Restaurant $restaurant;
    private Table $table;
    private AutoOrderService $service;
    private Order $order;

    public function setUp(): void
    {
        parent::setUp();
        $this->restaurant = $this->createTestRestaurant($this->getAdminUser());
        $this->table = $this->createTestTable($this->restaurant);
        $this->service = app(AutoOrderService::class);
    }

    /** Creates a recipe with a price, type, category and tags */
    private function createRecipe(string $name, float $price, string $type = 'dish', ?string $category = null, ?string $tags = null): Recipe
    {
        $recipe = $this->createTestRecipe($this->restaurant, $name);
        $recipe->price = $price;
        $recipe->type = $type;
        $recipe->category = $category;
        $recipe->tags = $tags;
        $recipe->save();
        return $recipe;
    }

    /** Seats a customer at the table with an auto-order and their own budget, who ignores the kitchen and sales by default */
    private function seatCustomer(array $autoOrder, ?float $budget = null, string $kitchen = KitchenPreference::IGNORES, int $seat = 1, string $sales = SalesPreference::IGNORES): Customer
    {
        $customer = $this->createTestCustomer($this->restaurant, $this->table, 'Guest ' . $seat, $seat);
        $customer->auto_order = $autoOrder;
        $customer->budget = $budget;
        $customer->kitchen_preference = $kitchen;
        $customer->sales_preference = $sales;
        $customer->save();
        return $customer;
    }

    /** Takes the order of the table, returning what was placed and whether everyone ordered by themselves */
    private function placeOrders(): array
    {
        $this->order = new Order();
        $this->order->restaurant_uuid = $this->restaurant->uuid;
        $this->order->table_uuid = $this->table->uuid;
        $this->order->status = Order::STATUS_TAKING;
        $this->order->ordered_at = $this->restaurant->getNow();
        $this->order->wait_offset = Order::DEFAULT_WAIT_OFFSET;
        $this->order->save();

        $complete = $this->service->placeOrders($this->order, $this->restaurant, $this->restaurant->getNow());
        return [$this->order->Items()->get(), $complete];
    }

    public function test_set_recipe_is_left_to_the_order_taker(): void
    {
        $soup = $this->createRecipe('Soup', 5);
        $customer = $this->seatCustomer([['recipe_uuid' => $soup->uuid]]);

        [$items, $complete] = $this->placeOrders();

        $this->assertCount(0, $items);
        $this->assertFalse($complete);
        $this->assertEquals($soup->uuid, $customer->fresh()->auto_order[0]['recipe_uuid']);
    }

    public function test_criteria_pick_a_matching_recipe(): void
    {
        $this->createRecipe('Water', 1, 'drink', 'water');
        $this->createRecipe('Black tea', 3, 'drink', 'tea');
        $fruity = $this->createRecipe('Berry tea', 3, 'drink', 'tea', 'fruity');
        $this->seatCustomer([['type' => 'drink', 'categories' => ['coffee', 'tea'], 'tags' => ['fruity']]]);

        [$items] = $this->placeOrders();

        $this->assertCount(1, $items);
        $this->assertEquals($fruity->uuid, $items[0]->recipe_uuid);
    }

    public function test_forbidden_categories_leave_out_recipes_of_them(): void
    {
        $this->createRecipe('Water', 1, 'drink', 'water');
        $tea = $this->createRecipe('Black tea', 3, 'drink', 'Tea');
        $this->seatCustomer([['type' => 'drink', 'forbidden_categories' => ['water']]]);

        [$items] = $this->placeOrders();

        $this->assertEquals([$tea->uuid], $items->pluck('recipe_uuid')->all());
    }

    /** Makes a recipe take an ingredient with tags */
    private function addIngredient(Recipe $recipe, string $name, ?string $tags = null): Ingredient
    {
        $ingredient = $this->createTestIngredient($this->restaurant, 1, $name);
        $ingredient->tags = $tags;
        $ingredient->save();

        $link = new RecipeIngredient();
        $link->recipe_uuid = $recipe->uuid;
        $link->ingredient_uuid = $ingredient->uuid;
        $link->amount = 1;
        $link->save();
        return $ingredient;
    }

    public function test_ingredient_tags_are_inherited_by_recipes(): void
    {
        $stew = $this->createRecipe('Stew', 5);
        $this->addIngredient($stew, 'Beef', 'Meat');
        $soup = $this->createRecipe('Vegetable soup', 5);
        $this->addIngredient($soup, 'Beef broth', 'meat-based');
        $this->seatCustomer([['tags' => ['meat']]]);

        [$items] = $this->placeOrders();

        $this->assertCount(1, $items);
        $this->assertEquals($stew->uuid, $items[0]->recipe_uuid);
        $this->assertEquals(['meat'], $stew->fresh()->getAllTags());
    }

    public function test_forbidden_tags_leave_out_recipes_with_them(): void
    {
        $stew = $this->createRecipe('Stew', 5);
        $this->addIngredient($stew, 'Beef', 'meat');
        $this->createRecipe('Soup', 5, 'dish', null, 'spicy');
        $salad = $this->createRecipe('Salad', 5);
        $this->seatCustomer([['type' => 'dish', 'forbidden_tags' => ['meat', 'spicy']]]);

        [$items] = $this->placeOrders();

        $this->assertCount(1, $items);
        $this->assertEquals($salad->uuid, $items[0]->recipe_uuid);
    }

    public function test_ingredient_criteria_pick_recipes_with_and_without(): void
    {
        $stew = $this->createRecipe('Stew', 5);
        $this->addIngredient($stew, 'Beef');
        $salad = $this->createRecipe('Salad', 5);
        $this->addIngredient($salad, 'Lettuce');
        $this->seatCustomer([['ingredients' => ['beef']]], null, false, 1);
        $this->seatCustomer([['forbidden_ingredients' => ['beef']]], null, false, 2);

        [$items] = $this->placeOrders();

        $this->assertEquals([$stew->uuid, $salad->uuid], $items->pluck('recipe_uuid')->all());
    }

    public function test_option_budget_skips_what_is_too_expensive(): void
    {
        $this->createRecipe('Fine wine', 20, 'drink');
        $beer = $this->createRecipe('Beer', 4, 'drink');
        $this->seatCustomer([['type' => 'drink', 'budget' => 5]]);

        [$items] = $this->placeOrders();

        $this->assertCount(1, $items);
        $this->assertEquals($beer->uuid, $items[0]->recipe_uuid);
    }

    public function test_option_nothing_fits_is_left_to_the_order_taker(): void
    {
        $this->createRecipe('Fine wine', 20, 'drink');
        $customer = $this->seatCustomer([['type' => 'drink', 'budget' => 5]]);

        [$items, $complete] = $this->placeOrders();

        $this->assertCount(0, $items);
        $this->assertFalse($complete);
        $this->assertTrue($customer->fresh()->auto_order[0]['recommendation']);
    }

    public function test_substitutes_are_left_to_the_order_taker_as_a_suggestion(): void
    {
        $cola = $this->createRecipe('Cola', 3, 'drink', 'soda');
        $this->createRecipe('Steak', 12, 'dish');
        $customer = $this->seatCustomer([['type' => 'drink', 'categories' => ['wine'], 'accepts_substitutes' => true]]);

        [$items, $complete] = $this->placeOrders();
        $this->assertCount(0, $items);
        $this->assertFalse($complete);

        $pending = $this->service->describePending($this->order, $this->restaurant)[0];
        $this->assertEquals([], $pending['choices']);
        $this->assertEquals([$cola->uuid], array_column($pending['substitutes'], 'uuid'));

        $this->order->status = Order::STATUS_TAKEN;
        $this->service->resolveOption($this->order, $this->restaurant, $customer->fresh(), 0, $cola);
        $this->assertEquals(2, $this->order->substitutions);
        $this->assertEquals(['Cola'], $this->order->Items()->pluck('name')->all());
    }

    public function test_substitutes_of_the_same_category_come_first_at_a_lower_penalty(): void
    {
        $cola = $this->createRecipe('Cola', 3, 'drink', 'soda');
        $lemonade = $this->createRecipe('Lemonade', 3, 'drink', 'soda');
        $customer = $this->seatCustomer([['type' => 'drink', 'categories' => ['soda'], 'tags' => ['spicy'], 'accepts_substitutes' => true]]);
        $this->createRecipe('Water', 1, 'drink', 'water');
        $this->takeOrder();

        $substitutes = $this->service->describePending($this->order, $this->restaurant)[0]['substitutes'];
        $this->assertEquals([1, 1, 2], array_column($substitutes, 'penalty'));
        $this->assertEquals('Water', $substitutes[2]['name']);

        $this->settle($customer, Recipe::where('name', 'Water')->first());
        $this->assertEquals(2, $this->order->fresh()->substitutions);
    }

    public function test_substitutes_are_not_suggested_without_accepting_them(): void
    {
        $cola = $this->createRecipe('Cola', 3, 'drink', 'soda');
        $customer = $this->seatCustomer([['type' => 'drink', 'categories' => ['wine']]]);

        $this->placeOrders();

        $this->assertEquals([], $this->service->describePending($this->order, $this->restaurant)[0]['substitutes']);
        $this->order->status = Order::STATUS_TAKEN;
        $this->expectException(\InvalidArgumentException::class);
        $this->service->resolveOption($this->order, $this->restaurant, $customer->fresh(), 0, $cola);
    }

    public function test_substitutes_avoid_what_is_refused_and_flag_what_is_over_budget(): void
    {
        $this->createRecipe('Cola', 3, 'drink', 'soda');
        $wine = $this->createRecipe('Fine wine', 20, 'drink', 'wine');
        $customer = $this->seatCustomer([['type' => 'drink', 'categories' => ['beer'], 'forbidden_categories' => ['soda'], 'budget' => 5, 'accepts_substitutes' => true]]);
        $this->takeOrder();

        $substitutes = $this->service->describePending($this->order, $this->restaurant)[0]['substitutes'];
        $this->assertEquals([$wine->uuid], array_column($substitutes, 'uuid'));
        $this->assertEquals([true], array_column($substitutes, 'over_budget'));

        $this->expectException(InvalidArgumentException::class);
        $this->settle($customer, $wine);
    }

    public function test_order_with_an_auto_order_stays_taken_for_the_waiter(): void
    {
        $this->createRecipe('Soup', 5);
        $this->seatCustomer([['type' => 'dish']]);
        $order = new Order();
        $order->restaurant_uuid = $this->restaurant->uuid;
        $order->table_uuid = $this->table->uuid;
        $order->status = Order::STATUS_TAKING;
        $order->ordered_at = $this->restaurant->getNow();
        $order->save();

        app(WorkQueueService::class)->finishTakingOrder($order, $this->restaurant->getNow());

        $this->assertEquals(Order::STATUS_TAKEN, $order->fresh()->status);
        $this->assertEquals(1, $order->Items()->count());
    }

    public function test_option_without_a_chance_is_always_wanted(): void
    {
        $this->createRecipe('Soup', 5);
        $this->seatCustomer([['type' => 'dish'], ['type' => 'dish', 'chance' => 100]]);

        [$items] = $this->placeOrders();

        $this->assertCount(2, $items);
    }

    public function test_option_that_is_not_rolled_is_not_ordered(): void
    {
        $soup = $this->createRecipe('Soup', 5);
        $customer = $this->seatCustomer([['type' => 'dish', 'chance' => 0], ['recipe_uuid' => $soup->uuid, 'chance' => 0], ['type' => 'dish']]);

        [$items] = $this->placeOrders();

        $this->assertCount(1, $items);
        $this->assertNull($customer->fresh()->auto_order);
    }

    public function test_price_settles_anywhere_between_the_cheapest_and_most_expensive(): void
    {
        $recipes = [$this->createRecipe('Water', 1, 'drink'), $this->createRecipe('Beer', 5, 'drink'), $this->createRecipe('Fine wine', 10, 'drink')];
        $this->createRecipe('Dragon blood', 50, 'drink');
        for ($seat = 1; $seat <= 40; $seat++) {
            $this->seatCustomer([['type' => 'drink', 'budget' => 12]], null, KitchenPreference::IGNORES, $seat);
        }

        [$items] = $this->placeOrders();

        $this->assertEqualsCanonicalizing(array_column($recipes, 'uuid'), $items->pluck('recipe_uuid')->unique()->values()->all());
    }

    public function test_later_options_are_kept_affordable(): void
    {
        $this->createRecipe('Steak', 9, 'dish');
        $stew = $this->createRecipe('Stew', 6, 'dish');
        $water = $this->createRecipe('Water', 3, 'drink');
        $this->seatCustomer([['type' => 'dish'], ['type' => 'drink']], 10);

        [$items] = $this->placeOrders();

        $this->assertEqualsCanonicalizing([$stew->uuid, $water->uuid], $items->pluck('recipe_uuid')->all());
    }

    public function test_total_budget_is_shared_between_options(): void
    {
        $this->createRecipe('Soup', 6);
        $this->seatCustomer([['type' => 'dish'], ['type' => 'dish']], 10);

        [$items] = $this->placeOrders();

        $this->assertCount(1, $items);
    }

    public function test_customers_who_always_want_the_kitchen_only_pick_what_is_in_it(): void
    {
        $this->createRecipe('Soup', 5);
        $stew = $this->createRecipe('Stew', 5);
        $this->createTestMeal($this->restaurant, $stew, Meal::STATUS_COOKING);
        // Everyone has the same pick, so a few guests make sure it isn't down to chance
        for ($seat = 1; $seat <= 6; $seat++) {
            $this->seatCustomer([['type' => 'dish']], null, KitchenPreference::ALWAYS, $seat);
        }

        [$items] = $this->placeOrders();

        $this->assertCount(6, $items);
        $this->assertEquals([$stew->uuid], $items->pluck('recipe_uuid')->unique()->values()->all());
    }

    public function test_a_group_asks_for_two_meals_out_of_the_kitchen_at_most_when_it_can_pick_from_it(): void
    {
        $this->createRecipe('Soup', 5);
        $stew = $this->createRecipe('Stew', 5);
        $this->createTestMeal($this->restaurant, $stew, Meal::STATUS_COOKING);
        for ($seat = 1; $seat <= 8; $seat++) {
            $this->seatCustomer([['type' => 'dish']], null, KitchenPreference::IGNORES, $seat);
        }

        [$items] = $this->placeOrders();

        $this->assertCount(8, $items);
        $this->assertLessThanOrEqual(2, $items->where('recipe_uuid', '!=', $stew->uuid)->count());
    }

    public function test_a_group_asks_for_one_more_meal_out_of_the_kitchen_than_it_has_customers_open_to_it(): void
    {
        foreach (['Soup', 'Stew', 'Pie', 'Roast'] as $name) {
            $this->createRecipe($name, 5);
        }
        $customer = $this->seatCustomer([['type' => 'dish'], ['type' => 'dish'], ['type' => 'dish'], ['type' => 'dish']]);

        [$items] = $this->placeOrders();

        $this->assertCount(2, $items);
        $this->assertCount(2, $customer->fresh()->auto_order);
    }

    public function test_customers_who_always_want_the_kitchen_leave_the_rest_to_the_order_taker(): void
    {
        $this->createRecipe('Soup', 5);
        $customer = $this->seatCustomer([['type' => 'dish']], null, KitchenPreference::ALWAYS);

        [$items] = $this->placeOrders();

        $this->assertCount(0, $items);
        $this->assertTrue($customer->fresh()->auto_order[0]['recommendation']);
    }

    public function test_customers_who_prefer_the_kitchen_expect_to_wait_longer_for_what_is_not_in_it(): void
    {
        $this->createRecipe('Soup', 5);
        $this->seatCustomer([['type' => 'dish']], null, KitchenPreference::PREFERS);

        $this->placeOrders();

        $this->assertEquals(AutoOrderService::COOKING_WAIT_OFFSET, $this->order->wait_offset);
    }

    public function test_customers_who_prefer_the_kitchen_do_not_wait_longer_for_what_is_in_it(): void
    {
        $soup = $this->createRecipe('Soup', 5);
        $this->createTestMeal($this->restaurant, $soup, Meal::STATUS_COOKING);
        $this->seatCustomer([['type' => 'dish']], null, KitchenPreference::PREFERS);

        $this->placeOrders();

        $this->assertEquals(Order::DEFAULT_WAIT_OFFSET, $this->order->wait_offset);
    }

    public function test_customers_who_ignore_the_kitchen_do_not_wait_longer(): void
    {
        $this->createRecipe('Soup', 5);
        $this->seatCustomer([['type' => 'dish']]);

        $this->placeOrders();

        $this->assertEquals(Order::DEFAULT_WAIT_OFFSET, $this->order->wait_offset);
    }

    /** Puts a recipe on sale for the ongoing service */
    private function putOnSale(Recipe $recipe, float $price): void
    {
        $service = ServiceHistory::where('restaurant_uuid', $this->restaurant->uuid)->whereNull('ended_at')->first();
        if ($service === null) {
            $service = new ServiceHistory();
            $service->restaurant_uuid = $this->restaurant->uuid;
            $service->started_at = $this->restaurant->getNow();
            $service->save();
        }

        $sale = new Sale();
        $sale->service_uuid = $service->uuid;
        $sale->recipe_uuid = $recipe->uuid;
        $sale->price = $price;
        $sale->save();
    }

    public function test_customers_who_greatly_prefer_sales_always_pick_what_is_on_sale(): void
    {
        $this->createRecipe('Soup', 5);
        $stew = $this->createRecipe('Stew', 9);
        $this->putOnSale($stew, 8);
        // Everyone has the same pick, so a few guests make sure it isn't down to chance
        for ($seat = 1; $seat <= 6; $seat++) {
            $this->seatCustomer([['type' => 'dish']], null, KitchenPreference::IGNORES, $seat, SalesPreference::GREATLY);
        }

        [$items] = $this->placeOrders();

        $this->assertEquals([$stew->uuid], $items->pluck('recipe_uuid')->unique()->values()->all());
        $this->assertEquals([8.0], $items->pluck('price')->map(fn ($price) => (float) $price)->unique()->values()->all());
    }

    public function test_order_is_cleared_after_it_is_placed(): void
    {
        $this->createRecipe('Soup', 5);
        $customer = $this->seatCustomer([['type' => 'dish']]);

        $this->placeOrders();

        $this->assertNull($customer->fresh()->auto_order);
    }

    public function test_partial_table_is_not_complete(): void
    {
        $this->createRecipe('Soup', 5);
        $this->seatCustomer([['type' => 'dish']]);
        $this->createTestCustomer($this->restaurant, $this->table, 'Walk-in', 2);

        [$items, $complete] = $this->placeOrders();

        $this->assertCount(1, $items);
        $this->assertFalse($complete);
    }

    public function test_table_without_auto_orders_places_nothing(): void
    {
        $this->createTestCustomer($this->restaurant, $this->table);

        [$items, $complete] = $this->placeOrders();

        $this->assertCount(0, $items);
        $this->assertNull($complete);
    }

    /** Takes the order of the table, which leaves the set recipes and recommendations to be settled */
    private function takeOrder(): void
    {
        $this->placeOrders();
        $this->order->status = Order::STATUS_TAKEN;
        $this->order->save();
    }

    /** Settles a part of the auto-order of a customer, taking it off when there is no recipe */
    private function settle(Customer $customer, ?Recipe $recipe, int $index = 0): void
    {
        $this->service->resolveOption($this->order, $this->restaurant, $customer->fresh(), $index, $recipe);
    }

    public function test_set_recipe_is_settled_as_asked(): void
    {
        $soup = $this->createRecipe('Soup', 5);
        $customer = $this->seatCustomer([['recipe_uuid' => $soup->uuid]]);
        $this->takeOrder();

        $this->settle($customer, $soup);

        $items = $this->order->Items()->get();
        $this->assertCount(1, $items);
        $this->assertEquals($soup->uuid, $items[0]->recipe_uuid);
        $this->assertNull($customer->fresh()->auto_order);
        $this->assertEquals(0, $this->order->fresh()->substitutions);
    }

    public function test_accepted_variant_costs_nothing(): void
    {
        $soup = $this->createRecipe('Soup', 5);
        $variant = $this->createRecipe('Spicy soup', 6);
        $variant->parent_uuid = $soup->uuid;
        $variant->save();
        $customer = $this->seatCustomer([['recipe_uuid' => $soup->uuid, 'accepts_variants' => true]]);
        $this->takeOrder();

        $pending = $this->service->describePending($this->order, $this->restaurant)[0];
        $this->assertEquals([false, false], array_column($pending['choices'], 'penalty'));

        $this->settle($customer, $variant);

        $this->assertEquals(0, $this->order->fresh()->substitutions);
    }

    public function test_variants_are_not_offered_without_accepting_them(): void
    {
        $soup = $this->createRecipe('Soup', 5);
        $variant = $this->createRecipe('Spicy soup', 6);
        $variant->parent_uuid = $soup->uuid;
        $variant->save();
        $customer = $this->seatCustomer([['recipe_uuid' => $soup->uuid]]);
        $this->takeOrder();

        $this->expectException(InvalidArgumentException::class);
        $this->settle($customer, $variant);
    }

    public function test_criteria_can_be_filled_by_a_variant(): void
    {
        $juice = $this->createRecipe('Apple juice', 4, 'drink');
        $variant = $this->createRecipe('Sapphire apple juice', 6, 'drink');
        $variant->parent_uuid = $juice->uuid;
        $variant->save();
        $this->addIngredient($variant, 'Sapphire apple');
        $this->seatCustomer([['type' => 'drink', 'ingredients' => ['sapphire apple']]]);

        [$items] = $this->placeOrders();

        $this->assertEquals([$variant->uuid], $items->pluck('recipe_uuid')->all());
        $this->assertEquals(0, $this->order->fresh()->substitutions);
    }

    public function test_substitute_is_only_taken_when_accepted(): void
    {
        $soup = $this->createRecipe('Soup', 5, 'dish', 'soup');
        $broth = $this->createRecipe('Broth', 3, 'dish', 'soup');
        $accepting = $this->seatCustomer([['recipe_uuid' => $soup->uuid, 'accepts_substitutes' => true]], null, KitchenPreference::IGNORES, 1);
        $strict = $this->seatCustomer([['recipe_uuid' => $soup->uuid]], null, false, 2);
        $this->takeOrder();

        $this->settle($accepting, $broth);
        $this->assertEquals(1, $this->order->fresh()->substitutions);

        $this->expectException(InvalidArgumentException::class);
        $this->settle($strict, $broth);
    }

    public function test_substitute_of_another_category_is_refused(): void
    {
        $soup = $this->createRecipe('Soup', 5, 'dish', 'soup');
        $steak = $this->createRecipe('Steak', 9, 'dish', 'grill');
        $customer = $this->seatCustomer([['recipe_uuid' => $soup->uuid, 'accepts_substitutes' => true]]);
        $this->takeOrder();

        $this->expectException(InvalidArgumentException::class);
        $this->settle($customer, $steak);
    }

    public function test_recommendation_is_limited_to_the_criteria(): void
    {
        $tea = $this->createRecipe('Tea', 3, 'drink', 'tea');
        $beer = $this->createRecipe('Beer', 4, 'drink', 'beer');
        $this->createRecipe('Stew', 5);
        $customer = $this->seatCustomer([['recommendation' => true, 'type' => 'drink']]);
        $this->takeOrder();

        $pending = $this->service->describePending($this->order, $this->restaurant);
        $this->assertEqualsCanonicalizing([$tea->uuid, $beer->uuid], array_column($pending[0]['choices'], 'uuid'));

        $this->settle($customer, $beer);

        $this->assertEquals($beer->uuid, $this->order->Items()->first()->recipe_uuid);
        // Choosing for them is what they asked for, so it costs nothing
        $this->assertEquals(0, $this->order->fresh()->substitutions);
    }

    public function test_part_nothing_fits_has_a_reason(): void
    {
        $this->createRecipe('Cake', 20, 'dessert');
        $this->seatCustomer([['recommendation' => true, 'type' => 'dessert', 'budget' => 5], ['recommendation' => true, 'type' => 'starter']]);
        $this->takeOrder();

        $pending = $this->service->describePending($this->order, $this->restaurant);

        $this->assertSame([true], array_column($pending[0]['choices'], 'over_budget'));
        $this->assertEquals('Nothing on the menu fits within their budget', $pending[0]['reason']);
        $this->assertEquals('Nothing on the menu fits what they ask for', $pending[1]['reason']);
    }

    public function test_recommendation_marks_what_is_over_the_item_budget(): void
    {
        $tea = $this->createRecipe('Tea', 3, 'drink', 'tea');
        $wine = $this->createRecipe('Wine', 30, 'drink', 'wine');
        $customer = $this->seatCustomer([['recommendation' => true, 'type' => 'drink', 'budget' => 5]]);
        $this->takeOrder();

        $choices = $this->service->describePending($this->order, $this->restaurant)[0]['choices'];

        $this->assertEquals([false, true], [
            collect($choices)->firstWhere('uuid', $tea->uuid)['over_budget'],
            collect($choices)->firstWhere('uuid', $wine->uuid)['over_budget'],
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->settle($customer, $wine);
    }

    public function test_what_was_already_ordered_counts_against_the_order_budget(): void
    {
        $steak = $this->createRecipe('Steak', 12, 'dish', 'grill');
        $tea = $this->createRecipe('Tea', 5, 'drink', 'tea');
        $customer = $this->seatCustomer([['recipe_uuid' => $steak->uuid], ['recommendation' => true, 'type' => 'drink']], 15);
        $this->takeOrder();

        $this->settle($customer, $steak);

        $choices = $this->service->describePending($this->order, $this->restaurant)[0]['choices'];
        $this->assertEquals([true], array_column($choices, 'over_budget'));

        $this->expectException(InvalidArgumentException::class);
        $this->settle($customer, $tea, 1);
    }

    public function test_variant_over_the_budget_is_refused(): void
    {
        $soup = $this->createRecipe('Soup', 5);
        $variant = $this->createRecipe('Golden soup', 50);
        $variant->parent_uuid = $soup->uuid;
        $variant->save();
        $customer = $this->seatCustomer([['recipe_uuid' => $soup->uuid, 'accepts_variants' => true, 'budget' => 10]]);
        $this->takeOrder();

        $choices = $this->service->describePending($this->order, $this->restaurant)[0]['choices'];
        $this->assertEquals([false, true], array_column($choices, 'over_budget'));

        $this->expectException(InvalidArgumentException::class);
        $this->settle($customer, $variant);
    }

    public function test_set_recipe_out_of_budget_offers_its_type_as_a_double_cost_substitute(): void
    {
        $skewer = $this->createRecipe('Fish skewer', 30, 'dish', 'grill');
        $bread = $this->createRecipe('Rien bread', 18, 'dish', 'bakery');
        $this->createRecipe('Tea', 2, 'drink', 'tea');
        $customer = $this->seatCustomer([['recipe_uuid' => $skewer->uuid, 'accepts_substitutes' => true, 'budget' => 20]]);
        $this->takeOrder();

        $pending = $this->service->describePending($this->order, $this->restaurant)[0];
        $this->assertEquals('Nothing on the menu fits within their budget', $pending['reason']);
        $this->assertEquals([$skewer->uuid, $bread->uuid], array_column($pending['substitutes'], 'uuid'));
        $this->assertEquals([1, 2], array_column($pending['substitutes'], 'penalty'));
        $this->assertEquals([true, false], array_column($pending['substitutes'], 'over_budget'));

        $this->settle($customer, $bread);

        $this->assertEquals(2, $this->order->fresh()->substitutions);
    }

    public function test_substitute_over_the_budget_is_refused(): void
    {
        $soup = $this->createRecipe('Soup', 50, 'dish', 'soup');
        $broth = $this->createRecipe('Broth', 40, 'dish', 'soup');
        $customer = $this->seatCustomer([['recommendation' => true, 'type' => 'dish', 'category' => 'soup', 'accepts_substitutes' => true, 'budget' => 10]]);
        $this->takeOrder();

        $this->expectException(InvalidArgumentException::class);
        $this->settle($customer, $broth);
    }

    public function test_group_with_nothing_to_order_gives_up(): void
    {
        $this->createRecipe('Cake', 20, 'dessert');
        $customer = $this->seatCustomer([['recommendation' => true, 'type' => 'dessert', 'budget' => 5]]);
        $this->takeOrder();

        $this->assertTrue($this->service->giveUp($this->order, $this->restaurant));

        $this->assertEquals(1, $this->order->removals);
        $this->assertNull($customer->fresh()->auto_order);
    }

    public function test_group_that_gave_up_asks_for_the_bill(): void
    {
        $this->createRecipe('Cake', 20, 'dessert');
        $this->seatCustomer([['recommendation' => true, 'type' => 'dessert', 'budget' => 5]]);
        $this->order = new Order();
        $this->order->restaurant_uuid = $this->restaurant->uuid;
        $this->order->table_uuid = $this->table->uuid;
        $this->order->status = Order::STATUS_TAKING;
        $this->order->ordered_at = $this->restaurant->getNow();
        $this->order->wait_offset = Order::DEFAULT_WAIT_OFFSET;
        $this->order->save();

        app(WorkQueueService::class)->finishTakingOrder($this->order, $this->restaurant->getNow());

        $order = $this->order->fresh();
        $this->assertNotNull($order->bill_requested_at);
        $this->assertEquals(1, $order->removals);
        $this->assertCount(0, $order->Items()->get());
    }

    public function test_group_with_something_to_order_does_not_give_up(): void
    {
        $this->createRecipe('Cake', 20, 'dessert');
        $this->createRecipe('Pie', 3, 'dessert');
        $this->seatCustomer([['recommendation' => true, 'type' => 'dessert', 'budget' => 5], ['recommendation' => true, 'type' => 'starter']]);
        $this->takeOrder();

        $this->assertFalse($this->service->giveUp($this->order, $this->restaurant));
    }

    public function test_taking_a_part_off_costs_a_point_of_satisfaction(): void
    {
        $soup = $this->createRecipe('Soup', 5);
        $customer = $this->seatCustomer([['recipe_uuid' => $soup->uuid]]);
        $this->takeOrder();

        $this->settle($customer, null);

        $order = $this->order->fresh();
        $this->assertCount(0, $order->Items()->get());
        $this->assertEquals(1, $order->removals);
        $stages = app(SatisfactionService::class)->getServiceStages($order, $this->restaurant->getNow());
        $this->assertEquals(-SatisfactionService::SERVICE_QUALITY_PER_SATISFACTION, $stages['removals']);
        $this->assertNull($customer->fresh()->auto_order);
    }

    public function test_taking_off_everything_a_group_ordered_has_them_ask_for_the_bill(): void
    {
        $soup = $this->createRecipe('Soup', 5);
        $customer = $this->seatCustomer([['recipe_uuid' => $soup->uuid]]);
        $this->takeOrder();

        app(WorkQueueService::class)->settleAutoOrder($this->order, $this->restaurant, $customer, 0, null);

        $this->assertNotNull($this->order->fresh()->bill_requested_at);
    }

    public function test_taking_a_part_off_keeps_the_order_going_when_something_is_left(): void
    {
        $soup = $this->createRecipe('Soup', 5);
        $customer = $this->seatCustomer([['recipe_uuid' => $soup->uuid], ['recipe_uuid' => $soup->uuid]]);
        $this->takeOrder();

        app(WorkQueueService::class)->settleAutoOrder($this->order, $this->restaurant, $customer, 0, null);

        $this->assertNull($this->order->fresh()->bill_requested_at);
    }

    public function test_order_is_not_placed_before_the_auto_orders_are_settled(): void
    {
        $soup = $this->createRecipe('Soup', 5);
        $this->seatCustomer([['recipe_uuid' => $soup->uuid]]);
        $this->takeOrder();
        $item = new OrderItem();
        $item->order_uuid = $this->order->uuid;
        $item->recipe_uuid = $soup->uuid;
        $item->name = 'Soup';
        $item->price = 5;
        $item->save();

        $this->expectException(InvalidArgumentException::class);
        app(OrderService::class)->editOrder($this->restaurant, $this->order, [['item' => $item, 'customer' => null]]);
    }

    /** Takes a recipe off the menu */
    private function takeOffMenu(Recipe $recipe): void
    {
        $recipe->on_menu = false;
        $recipe->save();
    }

    public function test_customers_who_order_from_the_menu_skip_what_is_off_it(): void
    {
        $this->takeOffMenu($this->createRecipe('Soup', 5));
        $stew = $this->createRecipe('Stew', 5);
        // Everyone has the same pick, so a few guests make sure it isn't down to chance
        for ($seat = 1; $seat <= 6; $seat++) {
            $this->seatCustomer([['type' => 'dish']], null, KitchenPreference::IGNORES, $seat);
        }

        [$items] = $this->placeOrders();

        $this->assertCount(6, $items);
        $this->assertEquals([$stew->uuid], $items->pluck('recipe_uuid')->unique()->values()->all());
    }

    public function test_customers_who_ignore_the_menu_also_order_what_is_off_it(): void
    {
        $soup = $this->createRecipe('Soup', 5);
        $this->takeOffMenu($soup);
        $customer = $this->seatCustomer([['type' => 'dish']]);
        $customer->menu_preference = MenuPreference::IGNORES;
        $customer->save();

        [$items] = $this->placeOrders();

        $this->assertCount(1, $items);
        $this->assertEquals($soup->uuid, $items[0]->recipe_uuid);
    }

    public function test_customers_who_order_from_the_menu_order_nothing_when_it_has_nothing_to_offer(): void
    {
        $this->takeOffMenu($this->createRecipe('Soup', 5));
        $this->seatCustomer([['type' => 'dish']]);

        [$items] = $this->placeOrders();

        $this->assertCount(0, $items);
    }
}
