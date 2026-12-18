<?php

namespace App\Service\DnD\Restaurant;

use App\Models\DnD\Restaurant\Customer;
use App\Models\DnD\Restaurant\Employee;
use App\Models\DnD\Restaurant\Order;
use App\Models\DnD\Restaurant\OrderItem;
use App\Models\DnD\Restaurant\Restaurant;
use App\Models\DnD\Restaurant\ServedMeal;
use App\Models\DnD\Restaurant\Table;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;

/**
 * How satisfied customers are, from 1 up, made up of how they liked their meal and how they liked the service.
 * A meal is rated by its quality as it is served. The service is rated for the order as a whole, by how long the table
 * waited at each step and how well it was waited, and only counts once the order is finished
 */
class SatisfactionService
{
    /** @var int The lowest rating */
    public const int MIN = 1;

    /** @var int The lowest rating of a meal on its own */
    public const int MEAL_MIN = 0;
    /** @var int The highest rating of a meal on its own */
    public const int MEAL_MAX = 5;

    /** @var int How many points of meal quality add a satisfaction */
    public const int MEAL_QUALITY_PER_SATISFACTION = 5;
    /** @var int How many points of service quality add a satisfaction */
    public const int SERVICE_QUALITY_PER_SATISFACTION = 2;
    /** @var int What serving a portion that has gone old adds to how the meal is liked */
    private const int OLD = -1;
    /** @var int What serving a hot or cold portion that has gone lukewarm adds to how the meal is liked */
    private const int LUKEWARM = -1;

    /** @var int How many minutes of waiting for the waiter to take the order or bring the bill cost a point of service */
    public const int WAIT_MINUTES_PER_POINT = 5;
    /** @var int What the food arriving well before the table's wait offset adds, half of that in time */
    private const int SERVED_EARLY = 2;
    /** @var int What the food arriving before the table's wait offset adds */
    private const int SERVED_IN_TIME = 1;
    /** @var float The share of the waiters' hospitality that counts towards the service */
    public const float HOSPITALITY_SHARE = 0.5;
    /** @var int How much satisfaction a customer who is sent away loses on every portion they were served */
    public const int DISMISSED_PENALTY = 5;
    /** @var float The share of the cleaning skill of whoever cleaned a table that counts as satisfaction */
    public const float CLEANING_SHARE = 0.5;
    /** @var float The share of the service lost for each table a waiter waits beside this one, within their capacity */
    public const float EXTRA_TABLE_PENALTY = 0.1;
    /** @var float The share of the service lost for each table a waiter waits beyond their capacity */
    public const float OVER_CAPACITY_PENALTY = 0.25;

    //| Meals

    /**
     * Gets what being served at a moment adds to the quality of a portion: what a hot or cold one has lost by cooling
     * off, and what a fresh one gains
     * @param ServedMeal $plate The plated portion
     * @param Carbon $at When it is served, in the restaurant's time
     * @return array<string, float> The quality added, keyed by stage, leaving out what adds nothing. Empty for a
     *                              portion plated without a quality
     */
    public function getServingStages(ServedMeal $plate, Carbon $at): array
    {
        if ($plate->quality === null) {
            return [];
        }

        return array_filter([
            'temperature' => -$plate->getTemperatureLoss($plate->quality, $at),
            'fresh' => $plate->getFreshBonus($at),
        ]);
    }

    /**
     * Rates how satisfied the customer is with the meal of a portion as it is served: its quality divided by 5, less
     * when it is old and less when it is lukewarm, kept between 0 and 5. A portion plated without a quality counts as 0
     * @param ServedMeal $plate The plated portion
     * @param Carbon $at When it was served, in the restaurant's time
     * @return float The rating of the meal, before the service is added
     */
    public function rateMeal(ServedMeal $plate, Carbon $at): float
    {
        $quality = ($plate->quality ?? 0) + array_sum($this->getServingStages($plate, $at));
        $rating = $quality / self::MEAL_QUALITY_PER_SATISFACTION
            + ($plate->isOldAt($at) ? self::OLD : 0) + ($plate->isLukewarmAt($at) ? self::LUKEWARM : 0);

        return round(min(self::MEAL_MAX, max(self::MEAL_MIN, $rating)), 2);
    }

    //| Service

    /**
     * Gets what each step of an order added to its service quality, as it stands at a moment
     * - entrance: a point for every minute the table waited at the entrance before being seated
     * - ordering: a point for every 5 minutes it waited for the waiter to come and take the order
     * - substitutions: a point for every recipe of an auto-order that was swapped for another
     * - removals: a point of satisfaction, so two of quality, for every part of an auto-order that was taken off
     * - waiter: the hospitality of the waiters, by the share of the time they waited the table
     * - clean: half the cleaning skill of whoever cleaned the table the group was seated at, as satisfaction
     * - serving: a point for every 5 minutes the food took past the wait offset, or up to 2 for coming in time
     * - bill: a point for every 5 minutes it waited for the bill once it asked for it
     * - crowding: a point of satisfaction, so two of quality, for every other group that shared the table, by the share
     *   of the time they did
     * - workload: the share lost to the other tables the waiter waited at the same time
     * @param Order $order The order
     * @param Carbon $now The restaurant's current time
     * @return array<string, float> What each step added, keyed by step
     */
    public function getServiceStages(Order $order, Carbon $now): array
    {
        $stages = [
            'entrance' => (float) -$order->entrance_wait,
            'ordering' => (float) -floor($order->order_wait / self::WAIT_MINUTES_PER_POINT),
            'substitutions' => (float) -$order->substitutions,
            'removals' => (float) -$order->removals * self::SERVICE_QUALITY_PER_SATISFACTION,
            'waiter' => round($this->getWaiterBonus($order) * self::HOSPITALITY_SHARE, 2),
            'clean' => round($order->clean_bonus * self::SERVICE_QUALITY_PER_SATISFACTION, 2),
            'serving' => (float) $this->rateServing($order, $now),
            'bill' => $order->bill_requested_at !== null
                ? (float) -floor($this->minutesBetween($order->bill_requested_at, $now) / self::WAIT_MINUTES_PER_POINT)
                : 0.0,
            'crowding' => round(-$this->getCrowd($order) * self::SERVICE_QUALITY_PER_SATISFACTION, 2),
        ];

        $workload = $order->service_minutes > 0 ? $order->workload_minutes / $order->service_minutes : 0.0;
        $stages['workload'] = round(-abs(array_sum($stages)) * $workload, 2);

        return $stages;
    }

    /**
     * Gets the service quality of an order, as it stands at a moment
     * @param Order $order The order
     * @param Carbon $now The restaurant's current time
     * @return float The service quality
     */
    public function getServiceQuality(Order $order, Carbon $now): float
    {
        return round(array_sum($this->getServiceStages($order, $now)), 2);
    }

    /**
     * Combines how a meal was liked with the service quality of its order into a rating
     * @param float $meal The rating of the meal
     * @param float $service The service quality of the order
     * @return float The rating, at least MIN
     */
    public function combine(float $meal, float $service): float
    {
        return round(max(self::MIN, $meal + $service / self::SERVICE_QUALITY_PER_SATISFACTION), 2);
    }

    /**
     * Rates every served entry of an order, combining how its own meal was liked with the service as the order
     * finishes. Entries that were never served go without
     * @param Order $order The order
     * @param Carbon $now The restaurant's current time
     * @return OrderItem[] The entries that were rated now
     */
    public function rateOrder(Order $order, Carbon $now): array
    {
        $service = $this->getServiceQuality($order, $now);
        $rated = [];
        foreach ($order->Items as $item) {
            // Portions of customers who were sent away are rated already
            if ($item->meal_satisfaction === null || $item->satisfaction !== null) {
                continue;
            }

            $item->satisfaction = $this->combine($item->meal_satisfaction, $service);
            $item->save();
            $rated[] = $item;
        }

        return $rated;
    }

    /**
     * Rates the served portions of a customer who is sent away, with the service as it stands and the dismissal taken
     * off, which can leave them below the lowest rating
     * @param Customer $customer The customer
     * @param Carbon $now The restaurant's current time
     * @return OrderItem[] The entries that were rated
     */
    public function rateDismissed(Customer $customer, Carbon $now): array
    {
        $items = OrderItem::where('customer_uuid', $customer->uuid)->whereNull('satisfaction')->whereNotNull('meal_satisfaction')
            ->whereHas('Order', fn ($orders) => $orders->whereIn('status', Order::ACTIVE_STATUSES))->with('Order')->get();
        foreach ($items as $item) {
            $item->satisfaction = round($this->combine($item->meal_satisfaction, $this->getServiceQuality($item->Order, $now)) - self::DISMISSED_PENALTY, 2);
            $item->dismissed = true;
            $item->save();
        }

        return $items->all();
    }

    /**
     * Gets how satisfied the customer is with an entry: its rating once the order is finished, or what it would be
     * when finished with its meal and the service as they stand
     * @param OrderItem $item The entry
     * @param float $service The service quality of its order as it stands
     * @return float|null The rating, or null while it isn't served
     */
    public function estimate(OrderItem $item, float $service): ?float
    {
        if ($item->satisfaction !== null || $item->meal_satisfaction === null) {
            return $item->satisfaction;
        }

        return $this->combine($item->meal_satisfaction, $service);
    }

    /**
     * Gets the average rating of order entries, leaving out those that weren't rated
     * @param iterable<OrderItem> $items The order entries
     * @return float|null The average, with one decimal, or null when none was rated
     */
    public function average(iterable $items): ?float
    {
        $ratings = collect($items)->pluck('satisfaction')->filter(fn (?float $rating) => $rating !== null);
        return $ratings->isEmpty() ? null : round($ratings->avg(), 1);
    }

    /**
     * Gets the average of how well the meals of order entries were liked on their own, without the service
     * @param iterable<OrderItem> $items The order entries
     * @return float|null The average, with one decimal, or null when none was served
     */
    public function averageMeals(iterable $items): ?float
    {
        $ratings = collect($items)->pluck('meal_satisfaction')->filter(fn (?float $rating) => $rating !== null);
        return $ratings->isEmpty() ? null : round($ratings->avg(), 1);
    }

    /**
     * Moves the minutes the customers of a group waited at the entrance onto a new order of theirs. The group waited
     * as long as the one who waited longest
     * @param Table $table The table
     * @param int $group The group of the table
     * @return int How many minutes they waited
     */
    public function takeEntranceWait(Table $table, int $group): int
    {
        $members = Customer::where('table_uuid', $table->uuid)->where('table_group', $group);
        $wait = (int) (clone $members)->max('entrance_wait');
        $members->update(['entrance_wait' => 0]);

        return $wait;
    }

    /**
     * Moves the clean bonus the customers of a group were seated with onto a new order of theirs. The group has the
     * bonus of the one with the most
     * @param Table $table The table
     * @param int $group The group of the table
     * @return float The bonus, in satisfaction
     */
    public function takeCleanBonus(Table $table, int $group): float
    {
        $members = Customer::where('table_uuid', $table->uuid)->where('table_group', $group);
        $bonus = (float) (clone $members)->max('clean_bonus');
        $members->update(['clean_bonus' => 0]);

        return $bonus;
    }

    /**
     * Counts the other groups sharing the table of an order, each of which counts once however many it seats
     * @param Order $order The order
     * @return int How many other groups are seated at its table
     */
    public function countOtherGroups(Order $order): int
    {
        return Customer::where('table_uuid', $order->table_uuid)->where('table_group', '!=', $order->group)
            ->distinct()->count('table_group');
    }

    /**
     * Keeps track of how well the active orders of a restaurant are waited over a stretch of time: by whom, and how
     * many other tables their waiter waits at the same time
     * @param Restaurant $restaurant The restaurant
     * @param Collection<Employee> $employees The restaurant's employees
     * @param float $minutes How many minutes pass
     */
    public function trackService(Restaurant $restaurant, Collection $employees, float $minutes): void
    {
        $orders = Order::where('restaurant_uuid', $restaurant->uuid)->whereIn('status', Order::ACTIVE_STATUSES)
            ->with('Table')->get();
        $waiters = $employees->filter(fn (Employee $employee) => $employee->stations === null)->keyBy('uuid');
        // How many tables with an active order each waiter waits
        $tables = $orders->filter(fn (Order $order) => $order->Table?->employee_uuid !== null)
            ->groupBy(fn (Order $order) => $order->Table->employee_uuid)
            ->map(fn ($waited) => $waited->pluck('table_uuid')->unique()->count());

        foreach ($orders as $order) {
            $order->service_minutes = round($order->service_minutes + $minutes, 2);

            $order->crowd_minutes = round($order->crowd_minutes + $minutes * $this->countOtherGroups($order), 2);

            $waiter = $waiters[$order->Table?->employee_uuid ?? ''] ?? null;
            if ($waiter !== null) {
                $order->hospitality_minutes = round($order->hospitality_minutes + $minutes * $waiter->hospitality, 2);
                $order->workload_minutes = round($order->workload_minutes + $minutes * $this->getWorkload($tables[$waiter->uuid], $waiter->waiting_capacity), 2);
            }

            $order->save();
        }
    }

    /**
     * Gets the share of the service a waiter loses by waiting several tables at once
     * @param int $tables How many tables they wait
     * @param int $capacity How many tables they can wait at once
     * @return float The share lost, where 0 loses nothing
     */
    public function getWorkload(int $tables, int $capacity): float
    {
        $capacity = max(1, $capacity);
        return self::EXTRA_TABLE_PENALTY * (min($tables, $capacity) - 1) + self::OVER_CAPACITY_PENALTY * max(0, $tables - $capacity);
    }

    /**
     * What the waiters add to the service: their hospitality by the share of the time they waited the table. Before any
     * time has passed, that of the table's waiter as they wait it now
     */
    private function getWaiterBonus(Order $order): float
    {
        if ($order->service_minutes > 0) {
            return $order->hospitality_minutes / $order->service_minutes;
        }

        $waiter = Employee::find($order->Table?->employee_uuid);
        return $waiter !== null && $waiter->stations === null ? (float) $waiter->hospitality : 0.0;
    }

    /**
     * How many other groups shared the table on average, by the time they did. Before any time has passed, as many as
     * share it now
     */
    private function getCrowd(Order $order): float
    {
        return $order->service_minutes > 0 ? $order->crowd_minutes / $order->service_minutes : (float) $this->countOtherGroups($order);
    }

    /**
     * What the time the food took adds to the service, counted from when the order was taken until the last portion
     * arrived, or until now while some still have to. The time the waiter spends bringing it doesn't count
     */
    private function rateServing(Order $order, Carbon $now): int
    {
        // Until the order is noted down, nothing is being made for it
        if ($order->status === Order::STATUS_TAKING || $order->status === Order::STATUS_TAKEN) {
            return 0;
        }

        $wait = $this->minutesBetween($order->ordered_at, $order->fulfilled_at ?? $now) - OrderService::DELIVERY_MINUTES;
        if ($wait < $order->wait_offset / 2) {
            return self::SERVED_EARLY;
        }
        if ($wait < $order->wait_offset) {
            return self::SERVED_IN_TIME;
        }

        return -(int) floor(($wait - $order->wait_offset) / self::WAIT_MINUTES_PER_POINT);
    }

    /**
     * Gets how many minutes passed between two moments
     */
    private function minutesBetween(Carbon $from, Carbon $to): float
    {
        return max(0, ($to->getTimestamp() - $from->getTimestamp()) / 60);
    }
}
