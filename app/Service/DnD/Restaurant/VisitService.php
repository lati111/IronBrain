<?php

namespace App\Service\DnD\Restaurant;

use App\Enum\DnD\Restaurant\OrderMeal;
use App\Enum\DnD\Restaurant\VisitStage;
use App\Models\DnD\Restaurant\Customer;
use App\Models\DnD\Restaurant\Event;
use App\Models\DnD\Restaurant\Order;
use App\Models\DnD\Restaurant\OrderItem;
use App\Models\DnD\Restaurant\Restaurant;
use App\Models\DnD\Restaurant\Work;
use Carbon\Carbon;

/**
 * The visits of customers that arrived from the guestlist. A customer eats, and once they are done picks a moment
 * before their stay ends to look at staying on: for lunch when the rush is on or about to start, or for another meal
 * when their stay is about to end. A visit never goes past the customer's longest stay or the restaurant's closing time,
 * after which the customer pays and leaves. Leaving starts with asking for the bill, and they go once it is settled
 */
class VisitService
{
    /** How many minutes before the lunch rush customers start to consider staying for it */
    public const int LUNCH_LEAD = 30;

    /** How many minutes of the lunch rush have to be left for a customer to stay for it */
    public const int LUNCH_MINIMUM = 30;

    /** The longest stretch of time that passes in one go while a customer is eating, in minutes, so it is noticed when they finish */
    private const int EATING_STEP = 5;

    /** The most minutes that pass by themselves while customers are being seated */
    public const int MAX_SEATING_MINUTES = 30;

    /** The orders customers placed again while time passed, which the waiters are still taking */
    private array $reordered = [];

    /** Whether the time is moving until the orders placed again are taken */
    private bool $taking = false;

    public function __construct(
        private readonly WorkService $workService,
        private readonly OrderService $orderService,
        private readonly FloorService $floorService,
        private readonly WorkQueueService $workQueueService,
        private readonly EventService $eventService,
        private readonly SatisfactionService $satisfactionService,
        private readonly CustomerHistoryService $historyService,
        private readonly ReputationService $reputationService,
    ) {
    }

    //| Time

    /**
     * Moves the restaurant's time forward, stopping for the moments customers have to be seen to. Whatever the
     * customers do is done at the time they do it
     * @param Restaurant $restaurant The restaurant
     * @param int $minutes How many minutes pass
     */
    public function advance(Restaurant $restaurant, int $minutes): void
    {
        $end = $restaurant->getNow()->copy()->addMinutes($minutes);
        $this->process($restaurant);

        while ($restaurant->getNow()->lt($end)) {
            $now = $restaurant->getNow();
            [$next, $eating] = $this->getNext($restaurant);

            $step = (int) ceil(($end->getTimestamp() - $now->getTimestamp()) / 60);
            if ($next !== null) {
                $step = min($step, max(1, (int) ceil(($next->getTimestamp() - $now->getTimestamp()) / 60)));
            }
            if ($eating) {
                $step = min($step, self::EATING_STEP);
            }

            $this->workService->advanceTime($restaurant, $step);
            $this->process($restaurant);
        }

        $this->advanceUntilTaken($restaurant);
    }

    /**
     * Moves the time forward a minute at a time until the waiters are done taking the orders customers placed again while
     * time passed, so skipping to a customer ordering again lands on the order being taken. Tables nobody waits have no
     * order being taken, so nothing is waited for there
     * @param Restaurant $restaurant The restaurant
     */
    private function advanceUntilTaken(Restaurant $restaurant): void
    {
        if ($this->taking || $this->reordered === []) return;

        $this->taking = true;
        $orders = $this->reordered;
        $this->reordered = [];
        for ($minutes = 0; $minutes < self::MAX_SEATING_MINUTES; $minutes++) {
            if (!Work::whereIn('order_uuid', $orders)->where('billing', false)->whereNull('served_meal_uuid')->exists()) break;

            $this->advance($restaurant, 1);
        }
        $this->taking = false;
    }

    /**
     * Moves the time forward a minute at a time until everyone who was sent to a seat has sat down and the waiter has
     * taken the order of their table, so players seating customers don't have to wait it out. Customers still waiting at
     * the entrance are not waited for
     * @param Restaurant $restaurant The restaurant
     * @param string $tableUuid The uuid of the table they were seated at, whose order is waited for
     */
    public function advanceUntilSeated(Restaurant $restaurant, string $tableUuid): void
    {
        $tables = [$tableUuid];
        for ($minutes = 0; $minutes < self::MAX_SEATING_MINUTES; $minutes++) {
            $seating = Work::where('restaurant_uuid', $restaurant->uuid)->whereNotNull('customer_uuid')->get();
            $tables = array_unique([...$tables, ...$seating->pluck('table_uuid')->all()]);

            $taking = Work::where('restaurant_uuid', $restaurant->uuid)->whereIn('table_uuid', $tables)
                ->whereNotNull('order_uuid')->where('billing', false)->whereNull('served_meal_uuid')->exists();
            if ($seating->isEmpty() && !$taking) return;

            $this->advance($restaurant, 1);
        }
    }

    /**
     * Moves the time forward a minute at a time until the waiter has taken the bill of an order
     * @param Restaurant $restaurant The restaurant
     * @param Order $order The order whose bill is being taken
     */
    public function advanceUntilBilled(Restaurant $restaurant, Order $order): void
    {
        for ($minutes = 0; $minutes < self::MAX_SEATING_MINUTES; $minutes++) {
            if (!Work::where('order_uuid', $order->uuid)->where('billing', true)->exists()) return;

            $this->advance($restaurant, 1);
        }
    }

    /**
     * Sets the restaurant's time on its current date. Moving it forward goes through the moments in between, while
     * turning it back undoes none
     * @param Restaurant $restaurant The restaurant
     * @param string $time The time as H:i
     */
    public function setTime(Restaurant $restaurant, string $time): void
    {
        $now = $restaurant->getNow();
        $minutes = intdiv(Carbon::parse($now->format('Y-m-d') . ' ' . $time)->getTimestamp() - $now->getTimestamp(), 60);

        $this->advance($restaurant, max(0, $minutes));
        $this->workService->setTime($restaurant, $time);
    }

    /**
     * Lists the moments customers on a visit order another meal or ask for the bill
     * @param Restaurant $restaurant The restaurant
     * @return array The events, each with a label and the moment it happens at, in the restaurant's time
     */
    public function getEvents(Restaurant $restaurant): array
    {
        $now = $restaurant->getNow();
        $events = [];
        foreach ($this->getVisitors($restaurant) as $customer) {
            if ($customer->table_uuid === null) continue;

            $visit = $customer->visit;
            $event = match ($visit['stage']) {
                VisitStage::ORDERING => [$customer->getShownName() . ' orders again', $visit['at']],
                VisitStage::FINAL => [$customer->getShownName() . ' asks for the bill', $visit['ends_at']],
                default => null,
            };
            if ($event === null || $this->time($event[1])->lte($now)) continue;

            $events[] = ['label' => $event[0], 'at' => $this->time($event[1])];
        }

        return $events;
    }

    /**
     * Gets when the next visit has something to do that is known beforehand
     * @param Restaurant $restaurant The restaurant
     * @return array{0: Carbon|null, 1: bool} The moment, or null when there is none, and whether anyone is eating
     */
    private function getNext(Restaurant $restaurant): array
    {
        $next = null;
        $eating = false;
        foreach ($this->getVisitors($restaurant) as $customer) {
            $visit = $customer->visit;
            if ($visit['stage'] === VisitStage::LEAVING) continue;

            $moment = match (true) {
                $customer->table_uuid === null, in_array($visit['stage'], [VisitStage::EATING, VisitStage::BILL], true) => $this->time($visit['hard_end']),
                $visit['stage'] === VisitStage::FINAL => $this->time($visit['ends_at']),
                default => $this->time($visit['at']),
            };
            $moment = $moment->min($this->time($visit['hard_end']));

            $eating = $eating || ($customer->table_uuid !== null && !in_array($visit['stage'], [VisitStage::FINAL, VisitStage::BILL], true));
            $next = $next === null ? $moment : $next->min($moment);
        }

        return [$next, $eating];
    }

    //| Visits

    /**
     * Gets the customers that are on a visit
     * @param Restaurant $restaurant The restaurant
     * @return Customer[] The customers
     */
    private function getVisitors(Restaurant $restaurant): iterable
    {
        return Customer::where('restaurant_uuid', $restaurant->uuid)->whereNotNull('visit')->get();
    }

    /**
     * Sees to everything the visits have to do by the restaurant's current time
     * @param Restaurant $restaurant The restaurant
     */
    private function process(Restaurant $restaurant): void
    {
        $now = $restaurant->getNow();
        foreach ($this->getVisitors($restaurant) as $customer) {
            if ($customer->table_uuid === null) {
                $this->leaveEntrance($customer, $now);
                continue;
            }

            while ($this->step($restaurant, $customer, $now)) {
                // Every step moves the visit on a stage, until it has nothing left to do for now
            }
        }
    }

    /**
     * Sends a customer who never got seated off once their visit is over
     * @param Customer $customer The customer, waiting at the entrance
     * @param Carbon $now The restaurant's current time
     */
    private function leaveEntrance(Customer $customer, Carbon $now): void
    {
        if ($now->lt($this->time($customer->visit['hard_end']))) return;

        $customer->visit = null;
        $this->floorService->setAtEntrance($customer, null);
    }

    /**
     * Moves the visit of a seated customer on a stage when it is time
     * @param Restaurant $restaurant The restaurant
     * @param Customer $customer The customer
     * @param Carbon $now The restaurant's current time
     * @return bool Whether the visit moved on, or the customer left
     */
    private function step(Restaurant $restaurant, Customer $customer, Carbon $now): bool
    {
        $visit = $customer->visit;
        $stage = $visit['stage'];

        if ($stage === VisitStage::LEAVING) return false;

        if ($now->gte($this->time($visit['hard_end']))) {
            $this->startLeaving($customer);
            return false;
        }

        if ($stage === VisitStage::EATING) {
            // They look into staying on as their order arrives
            $served = $this->getServedAt($customer, $visit);
            if ($served === null) return false;

            $visit = $this->decide($visit, $served);
        } elseif ($stage === VisitStage::ORDERING && $this->time($visit['at'])->lte($now) && $this->getFinishedAt($customer, $visit) !== null) {
            // They order again once they are done with what they have
            $visit = $this->order($customer, $visit, $now);
        } elseif ($stage === VisitStage::FINAL && $now->gte($this->time($visit['ends_at'])) && $this->getFinishedAt($customer, $visit) !== null) {
            // They ask for the bill once their stay is over, and leave when it is settled
            $visit = $this->askForBill($restaurant, $customer, $visit, $now);
        } else {
            return false;
        }

        $customer->visit = $visit;
        $customer->save();
        return true;
    }

    /**
     * Gets when a customer finished what they ordered in their latest round, which is once everything they ordered
     * was eaten. Someone who ordered nothing finishes as the order is placed
     * @param Customer $customer The customer
     * @param array $visit Their visit
     * @return Carbon|null When they finished, or null when they haven't
     */
    private function getFinishedAt(Customer $customer, array $visit): ?Carbon
    {
        return $this->getRoundMoment($customer, $visit, 'consumed_at');
    }

    /**
     * Gets when a customer received what they ordered in their latest round, which is once everything they ordered
     * was brought to the table. Someone who ordered nothing receives it as the order is placed
     * @param Customer $customer The customer
     * @param array $visit Their visit
     * @return Carbon|null When they received it, or null when they haven't
     */
    private function getServedAt(Customer $customer, array $visit): ?Carbon
    {
        return $this->getRoundMoment($customer, $visit, 'served_at');
    }

    /**
     * Gets the moment the last portion a customer ordered in their latest round reached a state
     * @param Customer $customer The customer
     * @param array $visit Their visit
     * @param string $field The moment of a portion to wait for, served_at or consumed_at
     * @return Carbon|null The moment, or null while a portion hasn't reached it
     */
    private function getRoundMoment(Customer $customer, array $visit, string $field): ?Carbon
    {
        if (!empty($customer->auto_order)) {
            return null;
        }

        $orders = Order::where('table_uuid', $customer->table_uuid)->where('group', $customer->table_group)->where('ordered_at', '>=', $this->time($visit['since']))
            ->where('status', '!=', Order::STATUS_CANCELLED)->get();
        if ($orders->isEmpty() || $orders->whereIn('status', [Order::STATUS_TAKING, Order::STATUS_TAKEN])->isNotEmpty()) {
            return null;
        }

        $moments = [];
        foreach (OrderItem::whereIn('order_uuid', $orders->pluck('uuid'))->where('customer_uuid', $customer->uuid)->get() as $item) {
            $order = $orders->firstWhere('uuid', $item->order_uuid);
            if ($item->round !== $order->round) continue;

            // An order paid before it was eaten is as good as eaten
            $moment = $item->$field ?? ($order->status === Order::STATUS_FINISHED ? $order->paid_at : null);
            if ($moment === null) {
                return null;
            }

            $moments[] = $moment;
        }

        return $moments === [] ? $orders->max('ordered_at') : collect($moments)->max();
    }

    /**
     * Looks into whether a customer stays on as their order is served
     * - Lunch: when the rush is on or about to start and at least the minimum of it is left, within their longest
     *   stay. They roll for staying, and order somewhere in the rush and stay an extension from then
     * - Another meal: otherwise, they roll to order when their stay was to end, and stay an extension longer. That
     *   never reaches into the rush, and the rush is never joined for another meal
     * Either is only looked into once per visit
     * @param array $visit The visit of the customer
     * @param Carbon $at The moment they look into it
     * @return array The visit, with the customer set to order or to leave
     */
    private function decide(array $visit, Carbon $at): array
    {
        $day = $at->format('Y-m-d');
        $rushStart = Carbon::parse($day . ' ' . GuestlistService::LUNCH_START);
        $rushEnd = Carbon::parse($day . ' ' . GuestlistService::AFTERNOON_START);
        $hardEnd = $this->time($visit['hard_end']);
        $endsAt = $this->time($visit['ends_at']);

        $from = $at->copy()->max($rushStart);
        $minutes = intdiv($rushEnd->min($hardEnd)->getTimestamp() - $from->getTimestamp(), 60);
        $lunch = !in_array(OrderMeal::LUNCH, $visit['rolled'], true) && $at->lt($rushEnd)
            && $at->gte($rushStart->copy()->subMinutes(self::LUNCH_LEAD)) && $minutes >= self::LUNCH_MINIMUM;
        if ($lunch) {
            $visit['rolled'][] = OrderMeal::LUNCH;
            if (!$this->roll($visit['meals'][OrderMeal::LUNCH]['chance'])) {
                return $this->finish($visit);
            }

            $orderAt = $from->copy()->addMinutes(random_int(0, $minutes - self::LUNCH_MINIMUM));
            $stayEnd = $orderAt->copy()->addMinutes($this->rollExtension($visit))->min($hardEnd);
            $visit['ends_at'] = $this->format($endsAt->max($stayEnd));
            return $this->plan($visit, OrderMeal::LUNCH, $orderAt);
        }

        // The stay is extended from when it was to end, which stops short of the rush when that is ahead
        $base = $endsAt->max($at);
        $extendedEnd = $base->copy()->addMinutes($this->rollExtension($visit))->min($hardEnd);
        if ($base->lt($rushStart)) {
            $extendedEnd = $extendedEnd->min($rushStart);
        }
        $inRush = $base->gte($rushStart) && $base->lt($rushEnd);
        if (in_array(OrderMeal::EXTENDED, $visit['rolled'], true) || $inRush || $extendedEnd->lte($base)) {
            return $this->finish($visit);
        }

        $visit['rolled'][] = OrderMeal::EXTENDED;
        if (!$this->roll($visit['meals'][OrderMeal::EXTENDED]['chance'])) {
            return $this->finish($visit);
        }

        $visit['ends_at'] = $this->format($extendedEnd);
        return $this->plan($visit, OrderMeal::EXTENDED, $base);
    }

    /**
     * Has a customer stay on for a meal, which they order at a moment
     * @param array $visit The visit of the customer
     * @param string $meal One of the OrderMeal constants
     * @param Carbon $at When they order it
     * @return array The visit
     */
    private function plan(array $visit, string $meal, Carbon $at): array
    {
        $visit['stage'] = VisitStage::ORDERING;
        $visit['meal'] = $meal;
        $visit['at'] = $this->format($at);

        return $visit;
    }

    /**
     * Has a customer stay until their stay is over, without eating anything more
     * @param array $visit The visit of the customer
     * @return array The visit
     */
    private function finish(array $visit): array
    {
        $visit['stage'] = VisitStage::FINAL;
        $visit['at'] = null;

        return $visit;
    }

    /**
     * Places the order of a customer for the meal they stayed on for, and has the waiter take it. Their options and
     * budget for it are what they order from, and the waiter's order covers the rest of their group too
     * @param Customer $customer The customer
     * @param array $visit Their visit
     * @param Carbon $now The restaurant's current time
     * @return array The visit, with the customer eating again
     */
    private function order(Customer $customer, array $visit, Carbon $now): array
    {
        $meal = $visit['meals'][$visit['meal']];
        $customer->auto_order = $meal['auto_order'] === [] ? null : $meal['auto_order'];
        $customer->budget = $meal['budget'];
        $customer->save();

        $this->workQueueService->startOrderTaking($customer->Table, $now, $customer->table_group, again: true);
        $taking = Order::where('table_uuid', $customer->table_uuid)->where('group', $customer->table_group)->beingTaken()->first();
        if ($taking !== null) $this->reordered[] = $taking->uuid;
        $this->eventService->log($customer->Table->getRestaurant(), EventService::CUSTOMER_TAG . ' orders again', Event::SUBJECT_CUSTOMER, $customer->uuid, $now);

        $visit['stage'] = VisitStage::EATING;
        $visit['since'] = $this->format($now);
        $visit['at'] = null;

        return $visit;
    }

    /**
     * Has a customer ask for the bill, which starts the wait until it is settled for their group's orders. The waiter of
     * their table goes and takes the bill at once
     * @param Restaurant $restaurant The restaurant
     * @param Customer $customer The customer
     * @param array $visit Their visit
     * @param Carbon $now The restaurant's current time
     * @return array The visit, with the customer waiting for the bill
     */
    private function askForBill(Restaurant $restaurant, Customer $customer, array $visit, Carbon $now): array
    {
        $orders = Order::where('table_uuid', $customer->table_uuid)->where('group', $customer->table_group)
            ->whereIn('status', Order::ACTIVE_STATUSES)->whereNull('bill_requested_at')->get();
        foreach ($orders as $order) {
            $order->bill_requested_at = $now;
            $order->save();

            if ($customer->Table?->employee_uuid !== null) {
                $this->orderService->takeBill($restaurant, $order);
            }
        }

        $this->eventService->log($restaurant, EventService::CUSTOMER_TAG . ' asks for the bill', Event::SUBJECT_CUSTOMER, $customer->uuid, $now);

        $visit['stage'] = VisitStage::BILL;
        $visit['at'] = null;

        return $visit;
    }

    /**
     * Has the customers of a settled order that were waiting for the bill get ready to leave, which the owner then
     * confirms
     * @param Restaurant $restaurant The restaurant
     * @param Order $order The order that was settled
     */
    public function leaveBilled(Restaurant $restaurant, Order $order): void
    {
        $customers = Customer::where('table_uuid', $order->table_uuid)->where('table_group', $order->group)->whereNotNull('visit')->get();
        foreach ($customers as $customer) {
            if ($customer->visit['stage'] === VisitStage::BILL) {
                $this->startLeaving($customer);
            }
        }
    }

    /**
     * Sends off the customers of a group the owner picked. Those of the group who were ready to leave and weren't
     * picked stay seated, and are no longer on a visit
     * @param Restaurant $restaurant The restaurant
     * @param Customer $customer A seated customer of the group
     * @param string[] $uuids The uuids of the customers that leave
     */
    public function sendOff(Restaurant $restaurant, Customer $customer, array $uuids): void
    {
        $members = Customer::where('table_uuid', $customer->table_uuid)->where('table_group', $customer->table_group)->get();
        foreach ($members as $member) {
            if (in_array($member->uuid, $uuids, true)) {
                $this->leave($restaurant, $member);
            } elseif ($member->visit !== null && $member->visit['stage'] === VisitStage::LEAVING) {
                $member->visit = null;
                $member->save();
            }
        }
    }

    /**
     * Sends seated customers away at once, whatever their visit, which leaves them dissatisfied with what they were served
     * @param Restaurant $restaurant The restaurant
     * @param Customer[] $customers The seated customers that leave
     */
    public function dismiss(Restaurant $restaurant, iterable $customers): void
    {
        foreach ($customers as $customer) {
            $rated = $this->satisfactionService->rateDismissed($customer, $restaurant->getNow());
            $this->historyService->recordRatings($rated);
            $this->historyService->recordDismissal($customer);
            $this->reputationService->rate($restaurant, $rated);
            $this->reputationService->dismiss($restaurant);
            $this->eventService->log($restaurant, EventService::CUSTOMER_TAG . ' was dismissed and left unhappy', Event::SUBJECT_CUSTOMER, $customer->uuid);
            $this->leave($restaurant, $customer);
        }
    }

    /**
     * Changes when the customers of a seated customer's group plan to leave and whether they stay on for another meal.
     * Those already asking for the bill or ready to leave are left alone
     * @param Restaurant $restaurant The restaurant
     * @param Customer $customer A seated customer of the group
     * @param string|null $endsAt The time they leave as H:i, or null to keep it
     * @param bool|null $extends Whether they stay on, or null to leave it up to them
     */
    public function editVisit(Restaurant $restaurant, Customer $customer, ?string $endsAt, ?bool $extends): void
    {
        $leaveAt = $endsAt === null ? null : Carbon::parse($restaurant->getNow()->format('Y-m-d') . ' ' . $endsAt);
        $members = Customer::where('table_uuid', $customer->table_uuid)->where('table_group', $customer->table_group)->get();
        foreach ($members as $member) {
            $visit = $member->visit ?? ($leaveAt === null ? null : $this->startManualVisit($restaurant, $leaveAt));
            if ($visit === null) continue;

            if ($leaveAt !== null) {
                $visit['ends_at'] = $this->format($leaveAt);
                // The owner decides how long they stay, whatever their longest stay was
                $visit['hard_end'] = $this->format($leaveAt->max($this->time($visit['hard_end'])));
            }
            // A visit made for a customer without one has no meals to stay on for, and one that asked for the bill is over
            $over = in_array($visit['stage'], [VisitStage::BILL, VisitStage::LEAVING], true);
            if ($extends !== null && $visit['meals'] !== [] && !$over) {
                $visit = $extends ? $this->allowExtension($visit) : $this->declineExtension($visit);
            }

            $member->visit = $visit;
            $member->save();
        }
    }

    /**
     * Starts the visit of a customer made by hand, who stays until the time they were given and has nothing more to order
     * @param Restaurant $restaurant The restaurant
     * @param Carbon $leaveAt When they leave
     * @return array The visit
     */
    private function startManualVisit(Restaurant $restaurant, Carbon $leaveAt): array
    {
        return [
            'stage' => VisitStage::FINAL,
            'since' => $this->format($restaurant->getNow()),
            'at' => null,
            'meal' => OrderMeal::MAIN,
            'rolled' => [],
            'extension' => [0, 0],
            'ends_at' => $this->format($leaveAt),
            'hard_end' => $this->format($leaveAt),
            'meals' => [],
        ];
    }

    /**
     * Has a customer look into staying on again, which they are sure to do
     * @param array $visit The visit of the customer
     * @return array The visit
     */
    private function allowExtension(array $visit): array
    {
        $visit['rolled'] = array_values(array_diff($visit['rolled'], [OrderMeal::LUNCH, OrderMeal::EXTENDED]));
        foreach ([OrderMeal::LUNCH, OrderMeal::EXTENDED] as $meal) {
            $visit['meals'][$meal]['chance'] = 100;
        }
        if ($visit['stage'] === VisitStage::FINAL) {
            $visit['stage'] = VisitStage::EATING;
        }

        return $visit;
    }

    /**
     * Has a customer stay until their stay is over, without looking into staying on
     * @param array $visit The visit of the customer
     * @return array The visit
     */
    private function declineExtension(array $visit): array
    {
        $visit['rolled'] = array_values(array_unique([...$visit['rolled'], OrderMeal::LUNCH, OrderMeal::EXTENDED]));

        return $visit['stage'] === VisitStage::ORDERING ? $this->finish($visit) : $visit;
    }

    /**
     * Has a customer get ready to leave, waiting at their table for the owner to send them off
     * @param Customer $customer The customer
     */
    private function startLeaving(Customer $customer): void
    {
        $visit = $customer->visit;
        $visit['stage'] = VisitStage::LEAVING;
        $visit['at'] = null;
        $customer->visit = $visit;
        $customer->save();
    }

    /**
     * Has a customer pay and leave. Once nobody is left in their group, the waiter settles its orders, without
     * charging for the portions that never reached them
     * @param Restaurant $restaurant The restaurant
     * @param Customer $customer The customer
     */
    private function leave(Restaurant $restaurant, Customer $customer): void
    {
        $table = $customer->Table;
        $group = $customer->table_group;
        $customer->visit = null;
        $this->historyService->recordVisit($customer);
        $this->floorService->unseatCustomer($customer, null);

        if ($table === null || Customer::where('table_uuid', $table->uuid)->where('table_group', $group)->exists()) return;

        foreach (Order::where('table_uuid', $table->uuid)->where('group', $group)->whereIn('status', Order::ACTIVE_STATUSES)->get() as $order) {
            $this->orderService->finishOrder($restaurant, $order, true);
        }
    }

    //| Helpers

    /**
     * Picks how long a customer extends their stay by
     * @param array $visit The visit of the customer
     * @return int The minutes, between the lowest and highest extension of the visit
     */
    private function rollExtension(array $visit): int
    {
        return random_int($visit['extension'][0], $visit['extension'][1]);
    }

    /**
     * Rolls whether something happens
     * @param int $chance The chance, as a percentage
     * @return bool Whether it does
     */
    private function roll(int $chance): bool
    {
        return random_int(1, 100) <= $chance;
    }

    /**
     * Reads a time of a visit
     * @param string $time The time, as kept on the visit
     * @return Carbon The time
     */
    private function time(string $time): Carbon
    {
        return Carbon::parse($time);
    }

    /**
     * Writes a time of a visit
     * @param Carbon $time The time
     * @return string The time, as kept on the visit
     */
    private function format(Carbon $time): string
    {
        return $time->format(GuestlistService::VISIT_FORMAT);
    }
}
