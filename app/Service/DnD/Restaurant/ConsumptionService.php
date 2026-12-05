<?php

namespace App\Service\DnD\Restaurant;

use App\Models\DnD\Restaurant\Customer;
use App\Models\DnD\Restaurant\Event;
use App\Models\DnD\Restaurant\Order;
use App\Models\DnD\Restaurant\OrderItem;
use App\Models\DnD\Restaurant\Restaurant;
use App\Models\DnD\Restaurant\ServedMeal;
use App\Models\DnD\Restaurant\Work;
use Carbon\Carbon;

/**
 * Customers eating the portions served to them. Every customer eats their own portions one after another, each taking
 * the consume time of its recipe at their eating speed. Drinks are drunk along with whatever else they are eating, so
 * they only add time when they take longer than the rest
 */
class ConsumptionService
{
    /** @var string The type of recipe that is drunk along with other portions */
    public const string DRINK_TYPE = 'drink';

    public function __construct(
        private readonly WorkQueueService $workQueueService,
        private readonly EventService $eventService,
    ) {
    }

    /**
     * Lets every seated customer eat for a stretch of time. Portions for the table as a whole are nobody's to eat
     * @param Restaurant $restaurant The restaurant
     * @param Carbon $start When the stretch of time started, in the restaurant's time
     * @param float $minutes How many minutes pass
     */
    public function advance(Restaurant $restaurant, Carbon $start, float $minutes): void
    {
        $items = OrderItem::whereNotNull('customer_uuid')->whereNotNull('served_at')->whereNull('consumed_at')
            ->whereHas('Order', fn ($orders) => $orders->where('restaurant_uuid', $restaurant->uuid)->whereIn('status', Order::ACTIVE_STATUSES))
            ->with('Recipe')->orderBy('served_at')->get();
        if ($items->isEmpty()) {
            return;
        }

        $customers = Customer::whereIn('uuid', $items->pluck('customer_uuid')->unique())->get()->keyBy('uuid');

        foreach ($items->groupBy('customer_uuid') as $customerUuid => $portions) {
            $this->eat($restaurant, $customers[$customerUuid], $portions, $start, $minutes);
        }
    }

    /**
     * Lists the moments customers finish eating everything that was served to them. Customers who still wait for part
     * of their order are left out, as it is not known when they finish
     * @param Restaurant $restaurant The restaurant
     * @return array The events, each with a label and the moment it happens at, in the restaurant's time
     */
    public function getEvents(Restaurant $restaurant): array
    {
        $now = $restaurant->getNow();
        $items = OrderItem::whereNotNull('customer_uuid')->whereNull('consumed_at')
            ->whereHas('Order', fn ($orders) => $orders->where('restaurant_uuid', $restaurant->uuid)->whereIn('status', Order::ACTIVE_STATUSES))
            ->with('Recipe')->orderBy('served_at')->get();
        $customers = Customer::whereIn('uuid', $items->pluck('customer_uuid')->unique())->get()->keyBy('uuid');

        $events = [];
        foreach ($items->groupBy('customer_uuid') as $customerUuid => $portions) {
            if ($portions->contains(fn (OrderItem $item) => $item->served_at === null)) continue;

            $speed = max(0.01, (float) $customers[$customerUuid]->eating_speed);
            $busyUntil = 0.0;
            $done = 0.0;
            foreach ($portions as $item) {
                $servedAt = max(0.0, ($item->served_at->getTimestamp() - $now->getTimestamp()) / 60);
                $drink = $item->Recipe?->type === self::DRINK_TYPE;
                $end = ($drink ? $servedAt : max($busyUntil, $servedAt)) + ($item->getConsumeTime() - $item->consume_progress) / $speed;
                $busyUntil = $drink ? $busyUntil : $end;
                $done = max($done, $end);
            }

            $events[] = ['label' => $customers[$customerUuid]->getShownName() . ' finishes eating', 'at' => $now->copy()->addSeconds((int) ceil($done * 60))];
        }

        return $events;
    }

    /**
     * Marks a served portion as eaten at a moment. Its plate stays on the table until the order is eaten, when the
     * waiter takes all of them back to the kitchen
     * @param Restaurant $restaurant The restaurant
     * @param OrderItem $item The portion
     * @param Carbon $at When it was eaten, in the restaurant's time
     */
    public function finish(Restaurant $restaurant, OrderItem $item, Carbon $at): void
    {
        $item->consumed_at = $at;
        $item->save();

        $order = Order::find($item->order_uuid);
        if ($item->customer_uuid !== null && !$order->Items()->where('customer_uuid', $item->customer_uuid)->whereNull('consumed_at')->exists()) {
            $this->eventService->log($restaurant, EventService::CUSTOMER_TAG . ' finished eating', Event::SUBJECT_CUSTOMER, $item->customer_uuid, $at);
        }

        if ($order->eaten_at !== null || $order->Items()->whereNull('consumed_at')->exists()) {
            return;
        }

        $order->eaten_at = $at;
        $order->save();

        $this->takeAway($restaurant, $order);
    }

    /**
     * Has the waiter of the table of an order take the plates that were brought for it back to the kitchen, leaving out
     * the ones that are already on their way back
     * @param Restaurant $restaurant The restaurant
     * @param Order $order The order
     */
    public function takeAway(Restaurant $restaurant, Order $order): void
    {
        $leaving = Work::where('clearing', true)->whereNotNull('served_meal_uuid')->pluck('served_meal_uuid');
        $plates = ServedMeal::whereIn('order_item_uuid', $order->Items()->whereNotNull('served_at')->pluck('uuid'))
            ->whereNotIn('uuid', $leaving)->orderBy('created_at')->get();

        $this->workQueueService->queueClearing($restaurant, $order->Table, $plates, OrderService::DELIVERY_MINUTES);
    }

    /**
     * Takes every plate that is still on a table back to the kitchen at once, as the service is over
     * @param Restaurant $restaurant The restaurant
     */
    public function clearTables(Restaurant $restaurant): void
    {
        foreach (ServedMeal::where('restaurant_uuid', $restaurant->uuid)->whereNotNull('order_item_uuid')->get() as $plate) {
            $this->workQueueService->clearPlate($plate);
        }
    }

    /**
     * Lets a customer eat their portions over a stretch of time. The portions that aren't drinks are eaten in the order
     * they were served, each starting once the one before is eaten and once it was served. Drinks are drunk from the
     * moment they were served, all at once
     * @param Restaurant $restaurant The restaurant
     * @param Customer $customer The customer
     * @param iterable<OrderItem> $portions Their portions that are served and not eaten yet, in the order they were served
     * @param Carbon $start When the stretch of time started, in the restaurant's time
     * @param float $minutes How many minutes pass
     */
    private function eat(Restaurant $restaurant, Customer $customer, iterable $portions, Carbon $start, float $minutes): void
    {
        $speed = max(0.01, (float) $customer->eating_speed);
        // How many minutes into the stretch the customer is done with the portions before
        $busyUntil = 0.0;

        foreach ($portions as $item) {
            $servedAt = max(0.0, ($item->served_at->getTimestamp() - $start->getTimestamp()) / 60);
            $drink = $item->Recipe?->type === self::DRINK_TYPE;
            $from = $drink ? $servedAt : max($busyUntil, $servedAt);
            $available = $minutes - $from;
            if ($available <= 0) {
                continue;
            }

            $needed = ($item->getConsumeTime() - $item->consume_progress) / $speed;
            $spent = min($needed, $available);
            $item->consume_progress = round($item->consume_progress + $spent * $speed, 2);
            if (!$drink) {
                $busyUntil = $from + $spent;
            }

            if ($needed > $available) {
                $item->save();
                continue;
            }

            $this->finish($restaurant, $item, $start->copy()->addSeconds((int) round(($from + $needed) * 60)));
        }
    }
}
