<?php

namespace App\Service\DnD\Restaurant;

use App\Enum\DnD\Restaurant\EquipmentStage;
use App\Enum\DnD\Restaurant\VisitStage;
use App\Enum\DnD\Restaurant\WorkStation;
use App\Models\DnD\Restaurant\Customer;
use App\Models\DnD\Restaurant\Boost;
use App\Models\DnD\Restaurant\Employee;
use App\Models\DnD\Restaurant\Event;
use App\Models\DnD\Restaurant\Equipment;
use App\Models\DnD\Restaurant\Meal;
use App\Models\DnD\Restaurant\Order;
use App\Models\DnD\Restaurant\Recipe;
use App\Models\DnD\Restaurant\Restaurant;
use App\Models\DnD\Restaurant\ServedMeal;
use App\Models\DnD\Restaurant\Table;
use App\Models\DnD\Restaurant\Work;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as BaseCollection;
use InvalidArgumentException;

/**
 * The queues of the work areas and of the waiters: adding jobs to them, looking them up, how fast they are worked
 * through, and what happens once a job is done. Finished prep and cleaning jobs stay until the whole queue of their
 * area is done, so the area's total progress only ever goes up
 */
class WorkQueueService
{
    /** @var int How many times what a waiter carries to a table they carry back to the kitchen in a trip */
    public const int CLEARING_CAPACITY_FACTOR = 2;

    public function __construct(
        private readonly KitchenService $kitchenService,
        private readonly InventoryService $inventoryService,
        private readonly SatisfactionService $satisfactionService,
        private readonly BoostService $boostService,
        private readonly FloorService $floorService,
        private readonly AutoOrderService $autoOrderService,
        private readonly EquipmentService $equipmentService,
        private readonly EventService $eventService,
    ) {
    }

    //| Queues

    /**
     * Adds a job at the end of a queue: of a work area, or of the waiter of a table
     * @param Restaurant $restaurant The restaurant
     * @param WorkStation $station The work area, or waiting for the jobs of a waiter
     * @param float $minutes How much work the job is, in minutes at normal speed
     * @param Employee|null $employee The employee cleaning the table, for a job of cleaning tables
     * @return Work The job
     */
    public function createJob(
        Restaurant $restaurant, WorkStation $station, float $minutes, ?Meal $meal = null, ?Equipment $equipment = null,
        int $amount = 1, ?Table $table = null, ?Order $order = null, ?ServedMeal $plate = null, ?Customer $customer = null,
        ?int $seat = null, ?Work $carrier = null, bool $clearing = false, ?int $group = null,
        bool $billing = false, ?Employee $employee = null,
    ): Work
    {
        $job = new Work();
        $job->restaurant_uuid = $restaurant->uuid;
        $job->station = $station;
        $job->meal_uuid = $meal?->uuid;
        $job->equipment_uuid = $equipment?->uuid;
        $job->table_uuid = $table?->uuid;
        $job->employee_uuid = $employee?->uuid;
        $job->order_uuid = $order?->uuid;
        $job->served_meal_uuid = $plate?->uuid;
        $job->customer_uuid = $customer?->uuid;
        $job->seat = $seat;
        $job->group = $group;
        $job->amount = $amount;
        $job->work = $minutes;
        $job->progress = 0;
        $job->carrier_uuid = $carrier?->uuid;
        $job->clearing = $clearing;
        $job->billing = $billing;
        // Plates carried along keep their place right behind the trip they are on
        $job->order = $carrier?->order
            ?? (int) Work::where('restaurant_uuid', $restaurant->uuid)->where('station', $station->value)->max('order') + 1;
        $job->save();

        return $job;
    }

    /**
     * Gets the queue of a work area, in the order its jobs are worked on
     * @param Restaurant $restaurant The restaurant
     * @param WorkStation $station The work area
     * @param bool $lock Whether to lock the jobs, as when they are about to be worked on
     * @param bool $withFinished Whether to include the finished jobs that wait for the rest of the queue
     * @return Collection<Work> The jobs
     */
    public function getQueue(Restaurant $restaurant, WorkStation $station, bool $lock = true, bool $withFinished = false): Collection
    {
        $query = Work::where('restaurant_uuid', $restaurant->uuid)
            ->where('station', $station->value)
            ->with(['Meal.Recipe', 'Equipment', 'Input', 'Output'])
            ->orderBy('order')
            ->orderBy('created_at');

        if (!$withFinished) {
            $query->whereColumn('progress', '<', 'work');
        }

        return $lock ? $query->lockForUpdate()->get() : $query->get();
    }

    /**
     * Gets a waiter's queue: the jobs of the tables they wait, in the order they were given, without the trips helpers
     * took over and the plates that are still being plated
     * @param string[] $tableUuids The uuids of the tables
     * @param bool $lock Whether to lock the jobs, as when they are about to be worked on
     * @return Collection<Work> The jobs
     */
    public function getWaitingQueue(array $tableUuids, bool $lock = true): Collection
    {
        $query = Work::where('station', WorkStation::WAITING->value)
            ->whereIn('table_uuid', $tableUuids)
            ->whereNull('employee_uuid')
            ->whereDoesntHave('ServedMeal', fn ($plate) => $plate->whereNull('plated_at'))
            ->with(['Table', 'Order', 'ServedMeal.Recipe', 'ServedMeal.OrderItem', 'Carrier', 'Carried.ServedMeal.Recipe'])
            ->orderBy('order')
            ->orderBy('created_at');

        return $lock ? $query->lockForUpdate()->get() : $query->get();
    }

    /**
     * Gets the trips a helper took over, in the order they were taken
     * @param Employee $helper The helper
     * @param bool $lock Whether to lock the jobs, as when they are about to be worked on
     * @return Collection<Work> The jobs
     */
    public function getHelperQueue(Employee $helper, bool $lock = true): Collection
    {
        $query = Work::where('station', WorkStation::WAITING->value)
            ->where('employee_uuid', $helper->uuid)
            ->with(['Table', 'ServedMeal.Recipe', 'Carrier', 'Carried.ServedMeal.Recipe'])
            ->orderBy('order')
            ->orderBy('created_at');

        return $lock ? $query->lockForUpdate()->get() : $query->get();
    }

    /**
     * Clears the finished jobs of a work area once nothing is left to do there, starting its total over
     * @param Restaurant $restaurant The restaurant
     * @param WorkStation $station The work area
     */
    public function clearIfDone(Restaurant $restaurant, WorkStation $station): void
    {
        if ($this->getQueue($restaurant, $station)->isEmpty()) {
            Work::where('restaurant_uuid', $restaurant->uuid)->where('station', $station->value)->delete();
        }
    }

    //| Speeds

    /**
     * Gets the combined speed of the employees working in a work area
     * @param Collection<Employee> $employees The restaurant's employees
     * @param WorkStation $station The work area
     * @return float The combined speed, or 0 when nobody works there
     */
    public function getSpeed(Collection $employees, WorkStation $station): float
    {
        return round($employees->filter(fn (Employee $employee) => $employee->worksAt($station))
            ->sum(fn (Employee $employee) => $employee->getSpeed($station)), 2);
    }

    /**
     * Gets the employees cleaning equipment, with their speed, fastest first. Those cleaning tables do so too when they
     * have no table to clean
     * @param Collection<Employee> $employees The restaurant's employees
     * @return array<string, float> The speed of each cleaner, keyed by their uuid
     */
    public function getCleaners(Collection $employees): array
    {
        $busy = Work::where('station', WorkStation::TABLE_CLEANING->value)->whereColumn('progress', '<', 'work')->pluck('employee_uuid')->all();

        return $employees
            ->filter(fn (Employee $employee) => $employee->cleaning_skill > 0 && ($employee->worksAt(WorkStation::CLEANING)
                || ($employee->worksAt(WorkStation::TABLE_CLEANING) && !in_array($employee->uuid, $busy, true))))
            ->sortBy([['cleaning_skill', 'desc'], ['name', 'asc']])
            ->mapWithKeys(fn (Employee $employee) => [$employee->uuid => $employee->cleaning_skill])
            ->all();
    }

    /**
     * Gets the queue of an employee cleaning tables, in the order the tables were given
     * @param Employee $employee The employee
     * @param bool $lock Whether to lock the jobs, as when they are about to be worked on
     * @return Collection<Work> The jobs
     */
    public function getTableQueue(Employee $employee, bool $lock = true): Collection
    {
        $query = Work::where('station', WorkStation::TABLE_CLEANING->value)
            ->where('employee_uuid', $employee->uuid)
            ->with('Table')
            ->orderBy('order')
            ->orderBy('created_at');

        return $lock ? $query->lockForUpdate()->get() : $query->get();
    }

    /**
     * Gets the employees waiting tables rather than working in a work area
     * @param Collection<Employee> $employees The restaurant's employees, with their tables
     * @return Collection<Employee> The waiters
     */
    public function getWaiters(Collection $employees): Collection
    {
        return $employees->filter(fn (Employee $employee) => $employee->stations === null && $employee->Tables->isNotEmpty());
    }

    /**
     * Gets how fast a job in the prep area goes at a moment: a meal at the speed its equipment and boosts give it, a
     * conversion at the speed the boosts on the prep area give it
     * @param Work $job The job
     * @param Carbon $at The moment, in the restaurant's time
     * @param BaseCollection $boosts The boosts that may be active
     * @return float The speed, where 1 is normal
     */
    public function getJobSpeed(Work $job, Carbon $at, BaseCollection $boosts): float
    {
        return $job->Meal !== null
            ? $this->boostService->getMealSpeed($job->Meal, EquipmentStage::PREP, $at, $boosts)
            : $this->boostService->getAreaSpeed(Boost::AREA_PREP, $at, $boosts);
    }

    /**
     * Works out how cleaning goes: the fastest cleaners take the first pieces in the queue, and each takes the next
     * piece as soon as theirs is clean. Boosts on the cleaning area make everyone clean faster while they last
     * @param Restaurant $restaurant The restaurant
     * @param Collection<Work> $queue The pieces still to clean, in order
     * @param array<string, float> $cleaners The speed of each cleaner, keyed by their uuid, fastest first
     * @param Carbon $start When cleaning starts, in the restaurant's time
     * @param float|null $limit How many minutes to work out, or null to work out until everything is clean
     * @return array When each finished piece was done in minutes from the start, the work done on the others, and
     *               the piece each cleaner starts on
     */
    public function scheduleCleaning(Restaurant $restaurant, Collection $queue, array $cleaners, Carbon $start, ?float $limit): array
    {
        // How much faster everyone cleans until the next boost runs out, and when that is in minutes from the start
        $boosts = $this->boostService->getBoosts($restaurant, $start);
        $boundaries = array_map(fn (Carbon $moment) => ($moment->getTimestamp() - $start->getTimestamp()) / 60,
            $this->boostService->getBoundaries($boosts, $start, null));
        $factor = fn (float $time) => $this->boostService->getAreaSpeed(Boost::AREA_CLEANING, $start->copy()->addSeconds((int) round($time * 60)), $boosts);

        $remaining = $queue->mapWithKeys(fn (Work $job) => [$job->uuid => $job->getRemaining()])->all();
        $pending = $queue->values()->all();
        $active = [];
        foreach ($cleaners as $cleanerUuid => $speed) {
            if ($pending !== []) {
                $active[$cleanerUuid] = array_shift($pending);
            }
        }

        $schedule = ['finished' => [], 'progress' => [], 'assigned' => $active];
        $time = 0.0;
        while ($active !== []) {
            // Until the first of the pieces being cleaned is done, or the next boost runs out
            $rate = $factor($time);
            $step = min(array_map(fn (string $cleanerUuid) => $remaining[$active[$cleanerUuid]->uuid] / ($cleaners[$cleanerUuid] * $rate), array_keys($active)));
            $next = collect($boundaries)->first(fn (float $boundary) => $boundary > $time + 0.0001);
            if ($next !== null && $time + $step > $next) {
                $step = $next - $time;
            }
            $last = $limit !== null && $time + $step > $limit;
            if ($last) {
                $step = $limit - $time;
            }
            $time += $step;

            foreach ($active as $cleanerUuid => $job) {
                $work = $step * $cleaners[$cleanerUuid] * $rate;
                $remaining[$job->uuid] -= $work;
                $schedule['progress'][$job->uuid] = ($schedule['progress'][$job->uuid] ?? 0) + $work;

                if (!$last && $remaining[$job->uuid] <= 0.0001) {
                    $schedule['finished'][$job->uuid] = $time;
                    unset($active[$cleanerUuid]);
                    if ($pending !== []) {
                        $active[$cleanerUuid] = array_shift($pending);
                    }
                }
            }

            if ($last) {
                break;
            }
        }

        return $schedule;
    }

    //| Finishing jobs

    /**
     * Does minutes of work straight away on jobs of a work area, as a boost does, finishing those with nothing left.
     * Once the whole area is done, its finished jobs are cleared
     * @param Restaurant $restaurant The restaurant
     * @param WorkStation $station The work area the jobs are in
     * @param BaseCollection<Work> $jobs The jobs
     * @param float $minutes How many minutes of work each job gets
     * @param Carbon $now The restaurant's current time
     */
    public function cutJobs(Restaurant $restaurant, WorkStation $station, BaseCollection $jobs, float $minutes, Carbon $now): void
    {
        foreach ($jobs as $job) {
            $job->progress = round(min($job->work, $job->progress + $minutes), 2);
            $job->isFinished() ? $this->finishJob($restaurant, $job, $now) : $job->save();
        }

        if ($jobs->isNotEmpty()) {
            $this->clearIfDone($restaurant, $station);
        }
    }

    /**
     * Finishes cleaning a table, which is clean for half the cleaning skill of the employee until a group is seated there
     * @param Restaurant $restaurant The restaurant
     * @param Work $job The job
     * @param Employee $cleaner The employee who cleaned it
     * @param Carbon $at When it finished, in the restaurant's time
     */
    public function finishTableCleaning(Restaurant $restaurant, Work $job, Employee $cleaner, Carbon $at): void
    {
        $table = $job->Table;
        $table->clean_bonus = $cleaner->cleaning_skill * SatisfactionService::CLEANING_SHARE;
        $table->save();
        $job->delete();

        $this->eventService->log($restaurant, $table->name . ' cleaned', at: $at);
    }

    /**
     * Finishes a job: the meal is prepped, the converted ingredient goes in the pile, or the pieces of equipment are
     * clean. The job stays, marked as finished, until the rest of its area's queue is done
     * @param Restaurant $restaurant The restaurant
     * @param Work $job The job
     * @param Carbon $at When it finished, in the restaurant's time
     */
    public function finishJob(Restaurant $restaurant, Work $job, Carbon $at): void
    {
        if ($job->station === WorkStation::PREP && $job->output_uuid !== null) {
            if ($job->Output !== null) {
                $this->inventoryService->addToPile($restaurant, $job->Output, $job->output_amount);
            }
            $this->eventService->log($restaurant, sprintf('%s converted', $job->Input?->name ?? 'Ingredients'), at: $at);
        } elseif ($job->station === WorkStation::PREP) {
            $meal = $job->Meal;
            if ($meal !== null && $meal->status === Meal::STATUS_PLANNED) {
                $this->kitchenService->finishPrep($restaurant, $meal, $at);
                $this->eventService->log($restaurant, ($meal->Recipe?->name ?? 'A meal') . ' prepped', Event::SUBJECT_MEAL, $meal->uuid, $at);
            }
        } else {
            $equipment = Equipment::where('uuid', $job->equipment_uuid)->lockForUpdate()->first();
            if ($equipment !== null) {
                $equipment->amount_dirty = max(0, $equipment->amount_dirty - $job->amount);
                $equipment->save();
            }
        }

        $job->progress = $job->work;
        $job->save();
    }

    /**
     * Finishes a waiter's job: the order is taken, the portion is served, or the customer is seated, after which the
     * waiter goes to take their order. Unlike the work
     * areas, waiters have no total to keep, so the job is cleared straight away
     * @param Work $job The job
     * @param Carbon $at When it finished, in the restaurant's time
     */
    public function finishWaitingJob(Work $job, Carbon $at): void
    {
        if ($job->clearing) {
            $this->finishClearing($job, $at);
            return;
        }

        if ($job->billing) {
            $job->Order->bill_taken_at = $at;
            $job->Order->save();
            $this->eventService->log($job->Order->getRestaurant(), 'Bill taken at ' . $job->Table?->name, Event::SUBJECT_ORDER, $job->order_uuid, $at);
        } elseif ($job->Order !== null) {
            $this->finishTakingOrder($job->Order, $at, $job->work);
        }

        if ($job->ServedMeal !== null) {
            $this->finishDelivery($job->ServedMeal, $at);
        }

        // The plates carried along arrive on the same trip, and their jobs go along with this one
        foreach ($job->Carried as $carried) {
            if ($carried->ServedMeal !== null) {
                $this->finishDelivery($carried->ServedMeal, $at);
            }
        }

        $customer = $job->Customer;
        $table = $job->Table;
        $job->delete();

        // The customer takes their seat, unless someone was seated there in the meantime, in which case they stay at
        // the entrance to be seated elsewhere
        if ($customer !== null && $table !== null) {
            try {
                $pickedUp = $at->copy()->subSeconds((int) round($job->work * 60));
                $this->floorService->seatCustomer($customer, $table, $job->seat, pickedUp: $pickedUp, group: $job->group);
            } catch (InvalidArgumentException) {
                return;
            }

            $this->eventService->log($table->getRestaurant(), EventService::CUSTOMER_TAG . ' seated at ' . $table->name, Event::SUBJECT_CUSTOMER, $customer->uuid, $at);

            $this->startOrderTaking($table->refresh(), $at, $customer->table_group);
        }
    }

    /**
     * Has the waiter of a table go and take an order straight after seating a customer there, or once a customer stays
     * on for another meal, for everyone in their group. Nothing is started when an order is already being taken, as that
     * one covers the group, or nobody waits the table
     * @param Table $table The table
     * @param Carbon $at When the customer was seated or asked to order, in the restaurant's time
     * @param int $group The group of the table that orders
     * @param bool $again Whether the group orders again, which adds a round to its latest order that is still active
     */
    public function startOrderTaking(Table $table, Carbon $at, int $group, bool $again = false): void
    {
        $orders = Order::where('table_uuid', $table->uuid)->where('group', $group);
        if ($table->employee_uuid === null || (clone $orders)->beingTaken()->exists()) {
            return;
        }

        $restaurant = $table->getRestaurant();
        $order = $again ? $orders->whereIn('status', [Order::STATUS_OPEN, Order::STATUS_FULFILLED])
            ->orderByDesc('ordered_at')->first() : null;
        if ($order !== null) {
            $order->startRound($at);
        } else {
            $order = new Order();
            $order->restaurant_uuid = $restaurant->uuid;
            $order->table_uuid = $table->uuid;
            $order->group = $group;
            $order->service_uuid = $restaurant->getCurrentService()?->uuid;
            $order->status = Order::STATUS_TAKING;
            $order->ordered_at = $at;
            $order->total_price = 0;
            $order->wait_offset = Order::DEFAULT_WAIT_OFFSET;
            $order->entrance_wait = $this->satisfactionService->takeEntranceWait($table, $group);
            $order->clean_bonus = $this->satisfactionService->takeCleanBonus($table, $group);
            $order->save();
        }

        $this->createJob($restaurant, WorkStation::WAITING, $order->getMembers()->count() * OrderService::ORDER_MINUTES_PER_CUSTOMER, table: $table, order: $order);
    }

    /**
     * The waiter is done taking an order. An order started without anything on it is then taken, waiting for what was
     * ordered to be noted down, while one placed with its items straight away opens to be served
     * @param Order $order The order
     * @param Carbon $at When they were done, in the restaurant's time
     * @param float $taking How many minutes taking it took, which the table doesn't count as waiting for the waiter
     */
    public function finishTakingOrder(Order $order, Carbon $at, float $taking = 0): void
    {
        if ($order->status !== Order::STATUS_TAKING) {
            return;
        }

        // Waiting for the waiter adds up over the rounds
        $order->order_wait = round($order->order_wait + max(0, ($at->getTimestamp() - $order->ordered_at->getTimestamp()) / 60 - $taking), 2);
        // Customers with an order set in advance place it themselves, after which the order stays taken so the waiter can
        // look it over, settle what was left to them and note down what the others at the table ordered
        $restaurant = $order->getRestaurant();
        $auto = $this->autoOrderService->placeOrders($order, $restaurant, $at);
        $ordered = $order->Items()->where('round', $order->round)->exists();
        $gaveUp = $auto === false && $this->autoOrderService->giveUp($order, $restaurant);
        $order->status = $ordered && $auto === null ? Order::STATUS_OPEN : Order::STATUS_TAKEN;
        // The table has ordered once the waiter has taken it, which is what its waiting is counted from
        $order->ordered_at = $at;
        $order->recalculate($at);
        $order->save();

        $this->eventService->log($restaurant, 'Order taken at ' . $order->Table?->name, Event::SUBJECT_ORDER, $order->uuid, $at);
        if ($gaveUp) {
            $this->askForBillUnsatisfied($order, $at);
        }
    }

    /**
     * Settles a part of a customer's auto-order that was left to the one taking the order. When taking it off leaves the
     * group with nothing to order, they ask for the bill and leave unsatisfied, as when nothing could be offered
     * @param Order $order The order that is being taken
     * @param Restaurant $restaurant The restaurant
     * @param Customer $customer The customer the part is of
     * @param int $index The place of the part in their auto-order
     * @param Recipe|null $recipe The recipe they picked, or null to take it off
     * @throws InvalidArgumentException Thrown when the part can't be settled that way
     */
    public function settleAutoOrder(Order $order, Restaurant $restaurant, Customer $customer, int $index, ?Recipe $recipe): void
    {
        $this->autoOrderService->resolveOption($order, $restaurant, $customer, $index, $recipe);

        $nothing = $recipe === null && !$order->Items()->where('round', $order->round)->exists()
            && $order->getMembers()->whereNotNull('auto_order')->doesntExist();
        if ($nothing) {
            $this->askForBillUnsatisfied($order, $restaurant->getNow());
        }
    }

    /**
     * Has a group that couldn't be given anything to order ask for the bill, which the waiter then takes. Those on a
     * visit wait for it to be settled before they leave
     * @param Order $order The order
     * @param Carbon $at When they gave up, in the restaurant's time
     */
    private function askForBillUnsatisfied(Order $order, Carbon $at): void
    {
        $order->bill_requested_at = $at;
        $order->save();
        $order->getMembers()->whereNotNull('visit')->get()->each(function (Customer $customer) {
            $customer->visit = array_merge($customer->visit, ['stage' => VisitStage::BILL, 'at' => null]);
            $customer->save();
        });

        $restaurant = $order->getRestaurant();
        $this->eventService->log($restaurant, 'Nothing to order for ' . $order->Table?->name . ', they ask for the bill', Event::SUBJECT_ORDER, $order->uuid, $at);
        if ($order->Table?->employee_uuid !== null) {
            $this->createJob($restaurant, WorkStation::WAITING, $order->getMembers()->count() * OrderService::BILL_MINUTES_PER_CUSTOMER, table: $order->Table, order: $order, billing: true);
        }
    }

    /**
     * Has the waiter of a table take the plates of an eaten order back to the kitchen, up to twice what they carry to
     * a table in a trip. Where nobody waits the table, the plates go back at once
     * @param Restaurant $restaurant The restaurant
     * @param Table|null $table The table, or null when it is gone
     * @param Collection<ServedMeal> $plates The plates on the table
     * @param float $minutes How long a trip takes
     */
    public function queueClearing(Restaurant $restaurant, ?Table $table, Collection $plates, float $minutes): void
    {
        $capacity = Employee::where('uuid', $table?->employee_uuid)->value('capacity') ?? Employee::DEFAULT_CAPACITY;
        if ($table?->employee_uuid === null || $minutes <= 0) {
            $plates->each(fn (ServedMeal $plate) => $this->clearPlate($plate));
            return;
        }

        foreach ($plates->chunk(max(1, $capacity * self::CLEARING_CAPACITY_FACTOR)) as $trip) {
            $leader = $this->createJob($restaurant, WorkStation::WAITING, $minutes, table: $table, plate: $trip->first(), clearing: true);
            foreach ($trip->skip(1) as $plate) {
                $this->createJob($restaurant, WorkStation::WAITING, 0, table: $table, plate: $plate, carrier: $leader, clearing: true);
            }
        }
    }

    /**
     * The waiter arrived in the kitchen with eaten plates, which returns their serving equipment dirty
     * @param Work $job The job of the trip
     * @param Carbon $at When they arrived, in the restaurant's time
     */
    private function finishClearing(Work $job, Carbon $at): void
    {
        $plates = collect([$job])->merge($job->Carried)->map(fn (Work $trip) => $trip->ServedMeal)->filter();
        $this->eventService->log($job->getRestaurant(), sprintf('%s taken away from %s', $plates->map(fn (ServedMeal $plate) => $plate->Recipe?->name ?? 'A plate')->unique()->implode(', '), $job->Table?->name), at: $at);
        $plates->each(fn (ServedMeal $plate) => $this->clearPlate($plate));
        $job->delete();
    }

    /**
     * Takes an eaten plate off for good, returning its serving equipment dirty. The jobs of the plate go with it
     * @param ServedMeal $plate The plate
     */
    public function clearPlate(ServedMeal $plate): void
    {
        $this->equipmentService->releaseEquipment($plate->getRestaurant(), $plate->equipment ?? [], dirty: true);
        $plate->delete();
    }

    /**
     * The waiter arrived with a plated portion, which serves the order entry it was set aside for. The customer rates
     * how they like the meal there and then, while the service only counts once the order is finished
     * @param ServedMeal $plate The plated portion
     * @param Carbon $at When they arrived, in the restaurant's time
     */
    public function finishDelivery(ServedMeal $plate, Carbon $at): void
    {
        $item = $plate->OrderItem;
        if ($item === null || $item->served_at !== null) {
            return;
        }

        $item->served_at = $at;
        $item->meal_satisfaction = $this->satisfactionService->rateMeal($plate, $at);
        $stages = $this->satisfactionService->getServingStages($plate, $at);
        $item->quality = $plate->quality !== null ? round($plate->quality + array_sum($stages), 2) : null;
        $item->quality_stages = $plate->quality_stages !== null ? $plate->quality_stages + $stages : null;
        $item->save();

        $order = $item->Order;
        $order->recalculate($at);
        $order->save();

        $this->eventService->log($plate->getRestaurant(), sprintf('%s served at %s', $plate->Recipe?->name ?? 'A plate', $order->Table?->name), Event::SUBJECT_ORDER, $order->uuid, $at);
    }
}
