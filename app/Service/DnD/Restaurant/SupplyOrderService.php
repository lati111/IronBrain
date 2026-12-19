<?php

namespace App\Service\DnD\Restaurant;

use App\Models\DnD\Restaurant\Ingredient;
use App\Models\DnD\Restaurant\Restaurant;
use App\Models\DnD\Restaurant\SupplyOrder;
use App\Models\DnD\Restaurant\Transaction;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The supply orders of a restaurant, which pay for a set of ingredients and have them delivered on the same date every
 * month
 */
class SupplyOrderService
{
    public function __construct(
        private readonly InventoryService $inventoryService,
        private readonly EventService $eventService,
    ) {
    }

    /**
     * Lists the restaurant's supply orders by the day they are delivered on
     * @param Restaurant $restaurant The restaurant
     * @return array The supply orders, each with what it delivers
     */
    public function getOrders(Restaurant $restaurant): array
    {
        $orders = SupplyOrder::where('restaurant_uuid', $restaurant->uuid)->orderBy('day')->orderBy('name')->get();
        $ingredients = Ingredient::whereIn('uuid', $orders->flatMap(fn (SupplyOrder $order) => array_column($order->items, 'ingredient_uuid')))
            ->get()->keyBy('uuid');

        return $orders->map(fn (SupplyOrder $order) => [
            'uuid' => $order->uuid,
            'name' => $order->name,
            'day' => $order->day,
            'cost' => $order->cost,
            'items' => array_map(fn (array $item) => [
                'ingredient_uuid' => $item['ingredient_uuid'],
                'name' => $ingredients->get($item['ingredient_uuid'])?->name,
                'amount' => $item['amount'],
            ], $order->items),
        ])->values()->all();
    }

    /**
     * Lists the ingredients a supply order can deliver
     * @param Restaurant $restaurant The restaurant
     * @return array The restaurant's ingredients by name, each with its uuid
     */
    public function getIngredients(Restaurant $restaurant): array
    {
        return Ingredient::where('restaurant_uuid', $restaurant->uuid)->orderBy('name')->get(['uuid', 'name'])->all();
    }

    /**
     * Sets up a supply order. Its first delivery is on the next time its day comes round, unless it is delivered today
     * as well
     * @param Restaurant $restaurant The restaurant
     * @param string $name What the order is shown as
     * @param int $day The day of the month it is delivered on
     * @param int $cost What it costs each time, in bits
     * @param array $items What is delivered, as ingredient_uuid and amount
     * @param bool $deliverNow Whether it is paid for and delivered today as well
     * @return SupplyOrder The supply order
     * @throws InvalidArgumentException Thrown when it is delivered today and the restaurant has less money than it costs
     */
    public function createOrder(Restaurant $restaurant, string $name, int $day, int $cost, array $items, bool $deliverNow = false): SupplyOrder
    {
        return DB::transaction(function () use ($restaurant, $name, $day, $cost, $items, $deliverNow) {
            $order = $this->saveOrder($restaurant, $name, $day, $cost, $items);
            if ($deliverNow) $this->deliver($restaurant, $order);

            return $order;
        });
    }

    /**
     * Saves a supply order that counts as delivered today
     */
    private function saveOrder(Restaurant $restaurant, string $name, int $day, int $cost, array $items): SupplyOrder
    {
        $order = new SupplyOrder();
        $order->restaurant_uuid = $restaurant->uuid;
        $order->name = $name;
        $order->day = $day;
        $order->cost = $cost;
        $order->items = array_map(fn (array $item) => [
            'ingredient_uuid' => $item['ingredient_uuid'],
            'amount' => round((float) $item['amount'], 2),
        ], $items);
        $order->last_delivered_on = $restaurant->date->format('Y-m-d');
        $order->save();

        return $order;
    }

    /**
     * Delivers every supply order that came due since it was last delivered, paying for it and putting what it
     * delivers on the pile. An order the restaurant can't pay for is left and tried again the next day
     * @param Restaurant $restaurant The restaurant
     */
    public function deliverDue(Restaurant $restaurant): void
    {
        $orders = SupplyOrder::where('restaurant_uuid', $restaurant->uuid)->get();
        foreach ($orders as $order) {
            if ($order->last_delivered_on->gte($order->getLastDue($restaurant->date))) {
                continue;
            }

            try {
                $this->deliver($restaurant, $order);
            } catch (InvalidArgumentException) {
                $this->eventService->log($restaurant, "Supply order {$order->name} could not be paid for");
            }
        }
    }

    /**
     * Pays for a supply order and delivers it
     * @param Restaurant $restaurant The restaurant
     * @param SupplyOrder $order The supply order
     * @throws InvalidArgumentException Thrown when the restaurant has less money than the order costs
     */
    private function deliver(Restaurant $restaurant, SupplyOrder $order): void
    {
        DB::transaction(function () use ($restaurant, $order) {
            $restaurant->spendMoney($order->cost);
            $restaurant->save();

            $ingredients = Ingredient::whereIn('uuid', array_column($order->items, 'ingredient_uuid'))->get()->keyBy('uuid');
            foreach ($order->items as $item) {
                $ingredient = $ingredients->get($item['ingredient_uuid']);
                if ($ingredient !== null) $this->inventoryService->addToPile($restaurant, $ingredient, $item['amount']);
            }

            $transaction = new Transaction();
            $transaction->restaurant_uuid = $restaurant->uuid;
            $transaction->type = Transaction::TYPE_SUPPLY;
            $transaction->title = $order->name;
            $transaction->description = 'Supply order delivered to the pile';
            $transaction->amount = -$order->cost;
            $transaction->occurred_at = $restaurant->getNow();
            $transaction->save();

            $order->last_delivered_on = $restaurant->date->format('Y-m-d');
            $order->save();

            $this->eventService->log($restaurant, "Supply order {$order->name} was delivered");
        });
    }
}
