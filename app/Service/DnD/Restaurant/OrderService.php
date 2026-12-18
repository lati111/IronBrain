<?php

namespace App\Service\DnD\Restaurant;

use App\Models\DnD\Restaurant\Customer;
use App\Models\DnD\Restaurant\Event;
use App\Models\DnD\Restaurant\Order;
use App\Models\DnD\Restaurant\OrderItem;
use App\Models\DnD\Restaurant\Recipe;
use App\Models\DnD\Restaurant\Restaurant;
use App\Models\DnD\Restaurant\Sale;
use App\Models\DnD\Restaurant\ServedMeal;
use App\Models\DnD\Restaurant\Table;
use App\Models\DnD\Restaurant\Work;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Orders at the tables: placing and editing them, bringing their portions, the portions being eaten, and finishing
 * or cancelling them. Taking an order and bringing a portion are jobs for the table's waiter, which take time as the
 * clock moves. An order is paid into the shift total once it is finished
 */
class OrderService
{
    /** @var int How long taking an order takes the waiter for each customer seated at the table, in minutes */
    public const int ORDER_MINUTES_PER_CUSTOMER = 2;

    /** @var int How long taking the bill takes the waiter for each customer in the group, in minutes */
    public const int BILL_MINUTES_PER_CUSTOMER = 2;
    /** @var int How long bringing a plated portion to its table takes the waiter, in minutes */
    public const int DELIVERY_MINUTES = 2;

    public function __construct(
        private readonly EquipmentService $equipmentService,
        private readonly WorkService $workService,
        private readonly SatisfactionService $satisfactionService,
        private readonly AutoOrderService $autoOrderService,
        private readonly ConsumptionService $consumptionService,
        private readonly EventService $eventService,
        private readonly CustomerHistoryService $historyService,
        private readonly ReputationService $reputationService,
    )
    {
    }

    /**
     * Describes the orders that are still being served or eaten, with how long ago they were placed and fulfilled
     * @param Restaurant $restaurant The restaurant
     * @return array The orders
     */
    public function describeOrders(Restaurant $restaurant): array
    {
        $now = $restaurant->getNow();

        return Order::where('restaurant_uuid', $restaurant->uuid)
            ->whereIn('status', Order::ACTIVE_STATUSES)
            ->with(['Items.Customer', 'Items.ServedMeal', 'Items.Recipe'])
            ->orderBy('ordered_at')
            ->orderBy('created_at')
            ->get()
            ->map(function (Order $order) use ($restaurant, $now) {
                $stages = $this->satisfactionService->getServiceStages($order, $now);
                $service = round(array_sum($stages), 2);
                $items = $order->Items->sortBy('created_at');
                // How satisfied the table would be paying now, or null before anything was served
                $ratings = $items->map(fn (OrderItem $item) => $this->satisfactionService->estimate($item, $service))
                    ->filter(fn (?float $rating) => $rating !== null);

                return [
                    'uuid' => $order->uuid,
                    'table_uuid' => $order->table_uuid,
                    'group' => $order->group,
                    'status' => $order->status,
                    'round' => $order->round,
                    'rounds' => $this->describeRounds($order, $items, $now),
                    'total_price' => $order->total_price,
                    'tip' => $order->tip,
                    'discount' => $order->discount,
                    'payable' => $order->getPayable(),
                    'wait_offset' => $order->wait_offset,
                    'ordered_at' => $order->ordered_at->format('H:i'),
                    'ordered_minutes_ago' => $this->minutesSince($order->ordered_at, $now),
                    'fulfilled_minutes_ago' => $order->fulfilled_at !== null ? $this->minutesSince($order->fulfilled_at, $now) : null,
                    'bill_requested' => $order->bill_requested_at !== null,
                    'bill_taken' => $order->bill_taken_at !== null,
                    'eaten' => $order->eaten_at !== null,
                    'satisfaction' => $ratings->isEmpty() ? null : round($ratings->avg(), 1),
                    'meal_satisfaction' => $this->satisfactionService->averageMeals($items),
                    'service_satisfaction' => round($service / SatisfactionService::SERVICE_QUALITY_PER_SATISFACTION, 2),
                    'service_quality' => $service,
                    'service_stages' => $stages,
                    // What the table's auto-orders still leave to the one taking the order
                    'pending' => $order->status === Order::STATUS_TAKEN ? $this->autoOrderService->describePending($order, $restaurant) : [],
                    'items' => $items->map(fn (OrderItem $item) => [
                        'uuid' => $item->uuid,
                        'round' => $item->round,
                        'recipe_uuid' => $item->recipe_uuid,
                        'name' => $item->name,
                        'customer_uuid' => $item->customer_uuid,
                        'customer_name' => $item->Customer?->getShownName(),
                        'price' => $item->price,
                        'served' => $item->served_at !== null,
                        // A plate set aside for it, which the waiter is bringing
                        'on_the_way' => $item->served_at === null && $item->ServedMeal !== null,
                        'consumed' => $item->consumed_at !== null,
                        // How much of the portion the customer has eaten, from 0 to 1
                        'eaten' => min(1, $item->consume_progress / max(1, $item->getConsumeTime())),
                        'quality' => $item->quality,
                        'quality_stages' => $item->quality_stages,
                        'meal_satisfaction' => $item->meal_satisfaction,
                        'satisfaction' => $this->satisfactionService->estimate($item, $service),
                        'dismissed' => $item->dismissed,
                    ])->values()->all(),
                ];
            })->values()->all();
    }

    /**
     * Describes how each round of an order is coming along. The current round is as the order is, while the rounds
     * before it are served and eaten by what their entries are
     * @param Order $order The order
     * @param Collection<OrderItem> $items The entries of the order, of every round
     * @param Carbon $now The restaurant's current time
     * @return array The rounds, from the first, each with its status, how long ago it was ordered and fulfilled, how
     *               long it could take and whether it is eaten
     */
    private function describeRounds(Order $order, Collection $items, Carbon $now): array
    {
        $rounds = [];
        for ($round = 1; $round <= $order->round; $round++) {
            if ($round === $order->round) {
                $rounds[] = [
                    'round' => $round,
                    'status' => $order->status,
                    'ordered_minutes_ago' => $this->minutesSince($order->ordered_at, $now),
                    'fulfilled_minutes_ago' => $order->fulfilled_at !== null ? $this->minutesSince($order->fulfilled_at, $now) : null,
                    'wait_offset' => $order->wait_offset,
                    'eaten' => $order->eaten_at !== null,
                ];
                continue;
            }

            $earlier = $items->where('round', $round);
            $served = $earlier->every(fn (OrderItem $item) => $item->served_at !== null);
            $rounds[] = [
                'round' => $round,
                'status' => $served ? Order::STATUS_FULFILLED : Order::STATUS_OPEN,
                'ordered_minutes_ago' => $this->minutesSince(Carbon::parse($order->rounds[$round - 1]['ordered_at']), $now),
                'fulfilled_minutes_ago' => $served && $earlier->isNotEmpty() ? $this->minutesSince($earlier->max('served_at'), $now) : null,
                'wait_offset' => $order->rounds[$round - 1]['wait_offset'],
                'eaten' => $earlier->every(fn (OrderItem $item) => $item->consumed_at !== null),
            ];
        }

        return $rounds;
    }

    /**
     * Describes the bill of a finished order: what each customer had and how much they liked it, what each step added
     * to the service, and what was paid for the food and in tips
     * @param Order $order The finished order
     * @param float $customerTips What the customers tipped as they paid, in bits
     * @param Carbon $now When it was finished, in the restaurant's time
     * @return array The bill
     */
    public function describeBill(Order $order, float $customerTips, Carbon $now): array
    {
        $stages = $this->satisfactionService->getServiceStages($order, $now);

        return [
            'table_name' => $order->Table?->name,
            'service_stages' => $stages,
            'service_quality' => round(array_sum($stages), 2),
            'service_satisfaction' => round(array_sum($stages) / SatisfactionService::SERVICE_QUALITY_PER_SATISFACTION, 2),
            'satisfaction' => $this->satisfactionService->average($order->Items),
            'items' => $order->Items->sortBy('created_at')->map(fn (OrderItem $item) => [
                'name' => $item->name,
                'customer_name' => $item->Customer?->getShownName(),
                'price' => $item->price,
                'quality' => $item->quality,
                'quality_stages' => $item->quality_stages,
                'meal_satisfaction' => $item->meal_satisfaction,
                'satisfaction' => $item->satisfaction,
                'dismissed' => $item->dismissed,
            ])->values()->all(),
            'food' => round($order->total_price - $order->discount, 2),
            'tip' => $order->tip,
            'customer_tip' => $customerTips,
            'payable' => $order->getPayable(),
        ];
    }

    //| Placing & editing

    /**
     * Places an order for a group at a table, which its waiter then takes, a while for each customer in the group. Each
     * item is a single portion of a recipe, for one customer of the group or for the group as a whole, and becomes an
     * entry of its own, at the recipe's sale price when it is on sale. It is paid for once finished
     * @param Restaurant $restaurant The restaurant
     * @param Table $table The table ordering
     * @param array $items The items, each with a recipe and the customer it is for, or null for the table. Without any,
     *                     the waiter goes to take the order, and what was ordered is noted down once they are done
     * @param int|null $waitOffset How many minutes the table may wait for its food, or null for the default
     * @param int|null $group The group of the table ordering, or null for the first one there
     * @return Order The placed order
     * @throws InvalidArgumentException Thrown when nobody waits the table, an order is already being taken for the group,
     *                                  or a customer isn't seated in it
     */
    public function placeOrder(Restaurant $restaurant, Table $table, array $items, ?int $waitOffset = null, ?int $group = null): Order
    {
        if ($table->employee_uuid === null) {
            throw new InvalidArgumentException('Nobody is waiting ' . $table->name);
        }

        $group ??= (int) $table->Customers()->min('table_group') ?: 1;

        // A waiter goes to take one order at a time for a group, which has to be noted down before the next
        $beingTaken = Order::where('table_uuid', $table->uuid)->where('group', $group)->beingTaken()->exists();
        if ($items === [] && $beingTaken) {
            throw new InvalidArgumentException('An order is already being taken at ' . $table->name);
        }

        $sales = $restaurant->getSalePrices();

        return DB::transaction(function () use ($restaurant, $table, $items, $sales, $waitOffset, $group) {
            $order = new Order();
            $order->restaurant_uuid = $restaurant->uuid;
            $order->table_uuid = $table->uuid;
            $order->group = $group;
            $order->service_uuid = $restaurant->getCurrentService()?->uuid;
            $order->status = Order::STATUS_TAKING;
            $order->ordered_at = $restaurant->getNow();
            $order->total_price = 0;
            $order->wait_offset = $waitOffset ?? Order::DEFAULT_WAIT_OFFSET;
            $order->entrance_wait = $this->satisfactionService->takeEntranceWait($table, $group);
            $order->clean_bonus = $this->satisfactionService->takeCleanBonus($table, $group);
            $order->save();

            foreach ($items as ['recipe' => $recipe, 'customer' => $customer]) {
                $this->addItem($order, $table, $recipe, $customer, $sales);
            }

            $order->recalculate($restaurant->getNow());
            $order->save();

            $minutes = $order->getMembers()->count() * self::ORDER_MINUTES_PER_CUSTOMER;
            $this->workService->queueOrderTaking($restaurant, $order, $table, $minutes);
            $this->eventService->log($restaurant, 'Order placed at ' . $table->name, Event::SUBJECT_ORDER, $order->uuid);

            return $order->refresh();
        });
    }

    /**
     * Edits the items of an order. Items that are kept can be given to another customer, items that aren't served
     * yet can be taken off, and new items can be added at the current price
     * @param Restaurant $restaurant The restaurant
     * @param Order $order The order
     * @param array $entries The items the order should have: existing ones with their item and customer, and new
     *                       ones with their recipe and customer
     * @param int|null $waitOffset How many minutes the table may wait for its food, or null to leave it as it is
     * @throws InvalidArgumentException Thrown when the order is done, a served item is taken off, nothing is left, a
     *                                  customer isn't seated in the group, or the auto-orders there aren't settled yet
     */
    public function editOrder(Restaurant $restaurant, Order $order, array $entries, ?int $waitOffset = null): void
    {
        $this->assertActive($order);
        if ($entries === []) {
            throw new InvalidArgumentException('Nothing was ordered');
        }

        // What was ordered is only known once the waiter is done taking it
        if ($order->status === Order::STATUS_TAKING && !$order->Items()->where('round', $order->round)->exists()) {
            throw new InvalidArgumentException('The order at ' . $order->Table->name . ' is still being taken');
        }

        // What the auto-orders ask for is settled first, as taking something off costs the service
        if ($order->status === Order::STATUS_TAKEN && $order->getMembers()->whereNotNull('auto_order')->exists()) {
            throw new InvalidArgumentException('The auto-orders at ' . $order->Table->name . ' still have to be settled');
        }

        $table = $order->Table;
        $sales = $restaurant->getSalePrices();

        DB::transaction(function () use ($restaurant, $order, $entries, $table, $sales, $waitOffset) {
            $kept = [];
            foreach ($entries as $entry) {
                /** @var OrderItem|null $item */
                $item = $entry['item'] ?? null;
                if ($item === null) {
                    $kept[] = $this->addItem($order, $table, $entry['recipe'], $entry['customer'], $sales)->uuid;
                    continue;
                }

                $this->assertSeated($entry['customer'], $table, $order->group);
                $item->customer_uuid = $entry['customer']?->uuid;
                $item->save();
                $kept[] = $item->uuid;
            }

            foreach ($order->Items()->where('round', $order->round)->whereNotIn('uuid', $kept)->get() as $removed) {
                // What has been brought to the table, or is on its way there, can't be taken off the order anymore
                if ($removed->served_at !== null) {
                    throw new InvalidArgumentException($removed->name . ' has already been served');
                }
                if ($removed->ServedMeal()->exists()) {
                    throw new InvalidArgumentException($removed->name . ' is on its way');
                }
                $removed->delete();
            }

            // Noting down what was ordered opens it to be served
            if ($order->status === Order::STATUS_TAKEN) {
                $order->status = Order::STATUS_OPEN;
            }
            if ($waitOffset !== null) {
                $order->wait_offset = $waitOffset;
            }

            $order->recalculate($restaurant->getNow());
            $order->save();
        });
    }

    /**
     * Has the table of an order order again, adding a round to the order that its waiter goes and takes
     * @param Restaurant $restaurant The restaurant
     * @param Order $order The order
     * @throws InvalidArgumentException Thrown when the order is done, nobody waits the table, or the order is still being
     *                                  taken
     */
    public function reorder(Restaurant $restaurant, Order $order): void
    {
        $this->assertActive($order);
        $table = $order->Table;
        if ($table?->employee_uuid === null) {
            throw new InvalidArgumentException('Nobody is waiting ' . $table?->name);
        }
        if (in_array($order->status, [Order::STATUS_TAKING, Order::STATUS_TAKEN], true)) {
            throw new InvalidArgumentException('The order at ' . $table->name . ' is still being taken');
        }

        DB::transaction(function () use ($restaurant, $order, $table) {
            $order->startRound($restaurant->getNow());
            $this->workService->queueOrderTaking($restaurant, $order, $table, $order->getMembers()->count() * self::ORDER_MINUTES_PER_CUSTOMER);
        });
    }

    /**
     * Sets the tip the table gives and the discount they get, which change what they pay once the order is finished
     * @param Order $order The order
     * @param float $tip The tip, in bits
     * @param float $discount The discount, in bits
     * @throws InvalidArgumentException Thrown when the order is done
     */
    public function setTipAndDiscount(Order $order, float $tip, float $discount): void
    {
        $this->assertActive($order);

        $order->tip = round($tip, 2);
        $order->discount = round($discount, 2);
        $order->save();
    }

    //| Serving & eating

    /**
     * Has the table's waiter bring a plated portion there, for the oldest entry of that recipe the table still waits
     * for that has no plate on its way yet. The plate is set aside for that entry straight away, and serves it once
     * the waiter arrives. Once every entry of an order is served, the order is fulfilled
     * @param Restaurant $restaurant The restaurant
     * @param ServedMeal $plate The plated portion
     * @param Table $table The table to bring it to
     * @throws InvalidArgumentException Thrown when it was already brought, has expired, nobody waits the table, or the table
     *                                  isn't waiting for it
     */
    public function deliverPlate(Restaurant $restaurant, ServedMeal $plate, Table $table): void
    {
        if ($plate->order_item_uuid !== null) {
            throw new InvalidArgumentException('This plate has already been served');
        }

        if ($plate->isSpoiledAt($restaurant->getNow())) {
            throw new InvalidArgumentException($plate->Recipe->name . ' has expired and can\'t be served');
        }

        if ($table->employee_uuid === null) {
            throw new InvalidArgumentException('Nobody is waiting ' . $table->name);
        }

        DB::transaction(function () use ($restaurant, $plate, $table) {
            $item = OrderItem::query()
                ->select(OrderItem::TABLE_NAME . '.*')
                ->join(Order::TABLE_NAME, Order::TABLE_NAME . '.uuid', '=', OrderItem::TABLE_NAME . '.order_uuid')
                ->where(Order::TABLE_NAME . '.table_uuid', $table->uuid)
                ->where(Order::TABLE_NAME . '.status', Order::STATUS_OPEN)
                ->where(OrderItem::TABLE_NAME . '.recipe_uuid', $plate->recipe_uuid)
                ->whereNull(OrderItem::TABLE_NAME . '.served_at')
                ->whereNotExists(fn ($query) => $query->from(ServedMeal::TABLE_NAME)
                    ->whereColumn(ServedMeal::TABLE_NAME . '.order_item_uuid', OrderItem::TABLE_NAME . '.uuid'))
                ->orderBy(Order::TABLE_NAME . '.ordered_at')
                ->orderBy(OrderItem::TABLE_NAME . '.created_at')
                ->lockForUpdate()
                ->first();

            if ($item === null) {
                throw new InvalidArgumentException(sprintf('%s isn\'t waiting for %s', $table->name, $plate->Recipe->name));
            }

            $plate->order_item_uuid = $item->uuid;
            $plate->save();

            $this->workService->queueDelivery($restaurant, $plate, $table, self::DELIVERY_MINUTES);
        });
    }

    /**
     * Marks a served portion as eaten. Once every portion of the order is eaten, the waiter clears the plates away. The
     * order stays until it is finished
     * @param Restaurant $restaurant The restaurant
     * @param OrderItem $item The portion
     * @throws InvalidArgumentException Thrown when the order is done, or the portion isn't served or already eaten
     */
    public function consumeItem(Restaurant $restaurant, OrderItem $item): void
    {
        $this->assertActive($item->Order);
        if ($item->served_at === null) {
            throw new InvalidArgumentException($item->name . ' hasn\'t been served yet');
        }
        if ($item->consumed_at !== null) {
            throw new InvalidArgumentException($item->name . ' has already been eaten');
        }

        $this->consumptionService->finish($restaurant, $item, $restaurant->getNow());
    }

    /**
     * Marks every served portion of an order that isn't eaten yet as eaten
     * @param Restaurant $restaurant The restaurant
     * @param Order $order The order
     * @throws InvalidArgumentException Thrown when the order is done, or nothing served is left to eat
     */
    public function consumeOrder(Restaurant $restaurant, Order $order): void
    {
        $this->assertActive($order);

        $items = $order->Items()->whereNotNull('served_at')->whereNull('consumed_at')->get();
        if ($items->isEmpty()) {
            throw new InvalidArgumentException('Nothing served is left to eat');
        }

        DB::transaction(function () use ($restaurant, $items) {
            foreach ($items as $item) {
                $this->consumeItem($restaurant, $item);
            }
        });
    }

    //| Finishing & cancelling

    /**
     * The table asks for the bill, after which the time until it is settled counts against the service
     * @param Restaurant $restaurant The restaurant
     * @param Order $order The order
     * @throws InvalidArgumentException Thrown when the order is done, or the bill was already asked for
     */
    public function requestBill(Restaurant $restaurant, Order $order): void
    {
        $this->assertActive($order);
        if ($order->bill_requested_at !== null) {
            throw new InvalidArgumentException($order->Table?->name . ' already asked for the bill');
        }

        $order->bill_requested_at = $restaurant->getNow();
        $order->save();
    }

    /**
     * Has the waiter of the table go and take the bill, which takes them a while for everyone in the group. Once they
     * arrive, the bill waits to be settled
     * @param Restaurant $restaurant The restaurant
     * @param Order $order The order
     * @throws InvalidArgumentException Thrown when the order is done, the table hasn't asked for the bill, nobody waits
     *                                  the table, or the bill is already being taken or was taken
     */
    public function takeBill(Restaurant $restaurant, Order $order): void
    {
        $this->assertActive($order);
        $table = $order->Table;
        if ($order->bill_requested_at === null) {
            throw new InvalidArgumentException($table?->name . ' has not asked for the bill');
        }
        if ($table?->employee_uuid === null) {
            throw new InvalidArgumentException('Nobody is waiting ' . $table?->name);
        }
        if ($order->bill_taken_at !== null || Work::where('order_uuid', $order->uuid)->where('billing', true)->exists()) {
            throw new InvalidArgumentException('The bill of ' . $table->name . ' is already being taken');
        }

        $this->workService->queueBilling($restaurant, $order, $table, $order->getMembers()->count() * self::BILL_MINUTES_PER_CUSTOMER);
    }

    /**
     * Finishes an order, as the table pays and is done. The customers rate their portions together with the service,
     * what they pay goes into the shift total, and the waiter takes the plates still on the table back to the kitchen
     * @param Restaurant $restaurant The restaurant
     * @param Order $order The order
     * @param bool $waiveUnserved Whether portions that never reached the table are not paid for, as when the customers
     *                            ask for the bill and leave
     * @return float What the customers tipped as they paid, in bits
     * @throws InvalidArgumentException Thrown when the order is already done
     */
    public function finishOrder(Restaurant $restaurant, Order $order, bool $waiveUnserved = false): float
    {
        $this->assertActive($order);

        return DB::transaction(function () use ($restaurant, $order, $waiveUnserved) {
            // The plates on their way go back at once, while the waiter takes the ones on the table away
            $this->clearPlates($restaurant, $order->Items()->whereNull('served_at')->pluck('uuid')->all());
            Work::where('order_uuid', $order->uuid)->delete();
            $this->consumptionService->takeAway($restaurant, $order);

            if ($waiveUnserved) {
                $this->waiveUnserved($restaurant, $order);
            }
            $rated = $this->satisfactionService->rateOrder($order, $restaurant->getNow());
            $this->historyService->recordRatings($rated);
            $this->reputationService->rate($restaurant, $rated);

            // Orders placed before they were paid on finishing are already in the shift total. The customers tip as
            // they pay, for the portions that satisfied them enough
            $tips = 0.0;
            if ($order->paid_at === null) {
                $customerTips = $this->getTipsByCustomer($order);
                $this->historyService->recordTips($customerTips);
                $tips = ceil(array_sum($customerTips));
                $order->tip = round($order->tip + $tips, 2);
                $restaurant->shift_total = round($restaurant->shift_total + $order->getPayable(), 2);
                $restaurant->save();
                $order->paid_at = $restaurant->getNow();
            }

            $order->status = Order::STATUS_FINISHED;
            $order->save();
            $this->eventService->log($restaurant, 'Bill settled at ' . $order->Table?->name . ', earning ' . Restaurant::formatMoney($order->getPayable()) . ' with ' . Restaurant::formatMoney($order->tip) . ' in tips', Event::SUBJECT_BILL, $order->uuid);

            return $tips;
        });
    }

    /**
     * Works out what the customers of an order tip as they pay. A customer tips for each of their portions that was
     * served leaving them at least as satisfied as they expect, a share of its price for each satisfaction from their
     * expectation on: their tip rate for meeting it, twice that for one above it, and so on. All together it never goes
     * over their tip cap, nor over their budget. Portions for the table as a whole, and of customers no longer around, go
     * without. The tip is rounded up to whole bits
     * @param Order $order The order
     * @return float What they tip together, in bits
     */
    public function getCustomerTips(Order $order): float
    {
        return ceil(array_sum($this->getTipsByCustomer($order)));
    }

    /**
     * Works out what each customer of an order tips as they pay, before it is rounded up
     * @param Order $order The order
     * @return array<string, float> What each tips, in bits, by customer uuid
     */
    public function getTipsByCustomer(Order $order): array
    {
        $tips = [];
        foreach ($order->Items()->with('Customer')->get()->whereNotNull('customer_uuid')->groupBy('customer_uuid') as $items) {
            $customer = $items->first()->Customer;
            if ($customer === null) {
                continue;
            }

            // Satisfaction counts in whole stars, so a portion that falls short of the next one doesn't earn its tip
            $tip = $items->filter(fn (OrderItem $item) => $item->satisfaction !== null && floor($item->satisfaction) >= $customer->tip_expectation)
                ->sum(fn (OrderItem $item) => $item->price * $customer->tip_rate / 100 * (floor($item->satisfaction) - $customer->tip_expectation + 1));
            // A customer with a budget never goes over it with their tip
            $cap = $customer->budget === null ? $customer->tip_cap : min($customer->tip_cap, max(0, $customer->budget - $items->sum('price')));
            $tips[$customer->uuid] = min($tip, $cap);
        }

        return $tips;
    }

    /**
     * Cancels an order, so nothing is paid for it. The serving equipment of anything on the table returns dirty. An
     * order that is on a later round only has that round cancelled, going back to the round before it
     * @param Restaurant $restaurant The restaurant
     * @param Order $order The order
     * @throws InvalidArgumentException Thrown when the order is already done
     */
    public function cancelOrder(Restaurant $restaurant, Order $order): void
    {
        $this->assertActive($order);
        if ($order->round > 1) {
            $this->cancelRound($restaurant, $order);
            return;
        }

        DB::transaction(function () use ($restaurant, $order) {
            $this->clearTable($restaurant, $order);

            // Orders placed before they were paid on finishing are already in the shift total, which they leave again
            if ($order->paid_at !== null) {
                $restaurant->shift_total = round($restaurant->shift_total - $order->getPayable(), 2);
                $restaurant->save();
                $order->paid_at = null;
            }

            $order->status = Order::STATUS_CANCELLED;
            $order->save();
        });
    }

    //| Sales

    /**
     * Puts a recipe on sale for the ongoing service, at a price that replaces its usual one until the service ends
     * @param Restaurant $restaurant The restaurant
     * @param Recipe $recipe The recipe
     * @param float $price The price during the service
     * @throws InvalidArgumentException Thrown when no service is ongoing
     */
    public function setSale(Restaurant $restaurant, Recipe $recipe, float $price): void
    {
        $service = $restaurant->getCurrentService();
        if ($service === null) {
            throw new InvalidArgumentException('No service is ongoing');
        }

        $sale = Sale::where('service_uuid', $service->uuid)->where('recipe_uuid', $recipe->uuid)->first() ?? new Sale();
        $sale->service_uuid = $service->uuid;
        $sale->recipe_uuid = $recipe->uuid;
        $sale->price = round($price, 2);
        $sale->save();
    }

    /**
     * Takes a recipe off sale, so it is ordered at its usual price again
     * @param Restaurant $restaurant The restaurant
     * @param Recipe $recipe The recipe
     */
    public function removeSale(Restaurant $restaurant, Recipe $recipe): void
    {
        $service = $restaurant->getCurrentService();
        if ($service !== null) {
            Sale::where('service_uuid', $service->uuid)->where('recipe_uuid', $recipe->uuid)->delete();
        }
    }

    //| Helpers

    /**
     * Adds a portion of a recipe to an order, at its sale price when it is on sale
     * @param array<string, float> $sales The sale prices, keyed by recipe uuid
     * @throws InvalidArgumentException Thrown when the customer isn't seated in the group of the order, or only orders
     *                                  from the menu and the recipe is off it
     */
    private function addItem(Order $order, ?Table $table, Recipe $recipe, ?Customer $customer, array $sales): OrderItem
    {
        $this->assertSeated($customer, $table, $order->group);
        if ($customer !== null && !$customer->ordersRecipe($recipe)) {
            throw new InvalidArgumentException($customer->getShownName() . ' only orders from the menu, and ' . $recipe->name . ' is off it');
        }

        $item = new OrderItem();
        $item->order_uuid = $order->uuid;
        $item->round = $order->round;
        $item->recipe_uuid = $recipe->uuid;
        $item->customer_uuid = $customer?->uuid;
        $item->name = $recipe->name;
        $item->price = $sales[$recipe->uuid] ?? $recipe->price;
        $item->save();

        return $item;
    }

    /**
     * Makes the portions of an order that never reached the table free, so they are not paid for. What they were worth
     * leaves the shift total again when the order was already counted in it
     */
    private function waiveUnserved(Restaurant $restaurant, Order $order): void
    {
        $payable = $order->getPayable();
        $order->Items()->whereNull('served_at')->update(['price' => 0]);
        $order->total_price = round((float) $order->Items()->sum('price'), 2);
        if ($order->paid_at === null) return;

        $restaurant->shift_total = round($restaurant->shift_total - $payable + $order->getPayable(), 2);
        $restaurant->save();
    }

    /**
     * Cancels the current round of an order, taking its entries and plates away and putting the order back on the round
     * before it. What the round was worth leaves the shift total again when the order was already counted in it
     */
    private function cancelRound(Restaurant $restaurant, Order $order): void
    {
        DB::transaction(function () use ($restaurant, $order) {
            $items = $order->Items()->where('round', $order->round);
            $plates = ServedMeal::whereIn('order_item_uuid', (clone $items)->pluck('uuid')->all())->pluck('uuid')->all();
            Work::whereIn('served_meal_uuid', $plates)->orWhere(fn ($taking) => $taking->where('order_uuid', $order->uuid)
                ->where('billing', false)->where('clearing', false)->whereNull('served_meal_uuid'))->delete();
            $this->clearPlates($restaurant, (clone $items)->pluck('uuid')->all());
            $items->delete();

            $payable = $order->getPayable();
            $order->endRound();
            $order->recalculate($restaurant->getNow());
            if ($order->paid_at !== null) {
                $restaurant->shift_total = round($restaurant->shift_total - $payable + $order->getPayable(), 2);
                $restaurant->save();
            }
            $order->save();
        });
    }

    /**
     * Clears the table of an order that is done: the plates on it or on their way are taken away, returning their
     * serving equipment dirty, and the waiter stops taking it
     */
    private function clearTable(Restaurant $restaurant, Order $order): void
    {
        $this->clearPlates($restaurant, $order->Items()->pluck('uuid')->all());
        Work::where('order_uuid', $order->uuid)->delete();
    }

    /**
     * Takes the plates brought for order entries off the table, returning their serving equipment dirty. The jobs of
     * bringing those still on their way go with them
     * @param string[] $itemUuids The uuids of the order entries
     */
    private function clearPlates(Restaurant $restaurant, array $itemUuids): void
    {
        foreach (ServedMeal::whereIn('order_item_uuid', $itemUuids)->get() as $plate) {
            $this->equipmentService->releaseEquipment($restaurant, $plate->equipment ?? [], dirty: true);
            $plate->delete();
        }
    }

    /**
     * @throws InvalidArgumentException Thrown when the order is finished or cancelled
     */
    private function assertActive(Order $order): void
    {
        if (!$order->isActive()) {
            throw new InvalidArgumentException('This order is already ' . $order->status);
        }
    }

    /**
     * @throws InvalidArgumentException Thrown when a customer isn't seated in the group at the table
     */
    private function assertSeated(?Customer $customer, ?Table $table, int $group): void
    {
        if ($customer !== null && $table !== null && ($customer->table_uuid !== $table->uuid || $customer->table_group !== $group)) {
            throw new InvalidArgumentException($customer->getShownName() . ' isn\'t seated in group ' . $group . ' at ' . $table->name);
        }
    }

    /**
     * Gets how many whole minutes have passed since a moment
     */
    private function minutesSince(Carbon $moment, Carbon $now): int
    {
        return max(0, intdiv($now->getTimestamp() - $moment->getTimestamp(), 60));
    }
}
