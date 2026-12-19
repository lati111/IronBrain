<?php

namespace App\Service\DnD\Restaurant;

use App\Enum\DnD\Restaurant\WorkStation;
use App\Models\DnD\Restaurant\Customer;
use App\Models\DnD\Restaurant\Conversion;
use App\Models\DnD\Restaurant\Employee;
use App\Models\DnD\Restaurant\Equipment;
use App\Models\DnD\Restaurant\Meal;
use App\Models\DnD\Restaurant\Order;
use App\Models\DnD\Restaurant\Restaurant;
use App\Models\DnD\Restaurant\ServedMeal;
use App\Models\DnD\Restaurant\Table;
use App\Models\DnD\Restaurant\Work;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The work that takes time as the clock moves, done in the order it was queued unless a job is prioritised:
 * - Prep is worked through one meal or conversion at a time, by everyone at prep together at their combined speed
 * - Cleaning is done a piece at a time, each piece by a single cleaner at their own speed, so several cleaners clean
 *   several pieces side by side
 * - Employees cleaning tables work through their own queue of tables one at a time, and clean equipment like the
 *   cleaners while they have none queued
 * - Waiters work through the jobs of the tables they wait one at a time: taking orders and bringing plated portions
 * - Helpers in the serving area take over the plates a waiter on a full trip has queued, and help the cleaners of tables
 * An area without employees gets nothing done
 */
class WorkService
{
    /** @var int How long seating a customer takes their waiter, in minutes, before they take the table's order */
    public const int SEATING_MINUTES = 1;

    /** @var int How long cleaning a table takes for every seat at it, in minutes at normal speed */
    public const int CLEANING_MINUTES_PER_SEAT = 2;

    /** @var int How many minutes pass between the moments helpers look for something to take over */
    public const int HELP_STEP_MINUTES = 1;

    public function __construct(
        private readonly WorkQueueService $workQueueService,
        private readonly HelpService $helpService,
        private readonly KitchenService $kitchenService,
        private readonly InventoryService $inventoryService,
        private readonly BoostService $boostService,
        private readonly FloorService $floorService,
        private readonly SatisfactionService $satisfactionService,
        private readonly GuestlistService $guestlistService,
        private readonly ConsumptionService $consumptionService,
        private readonly EquipmentService $equipmentService,
        private readonly PlatingService $platingService,
        private readonly MovingService $movingService,
        private readonly SupplyOrderService $supplyOrderService,
    ) {
    }

    //| Staff

    /**
     * Puts an employee to work in a work area, which takes them off the tables they wait, or stops them working
     * altogether when no area is given. Prep and cooking can be worked together, which has them prep at half speed.
     * Work done so far is kept, as work is only done when the clock moves. Tables queued for them to clean are dropped
     * once they stop cleaning tables
     * @param Employee $employee The employee
     * @param WorkStation|null $station The work area, or null to stop working
     * @param bool $combine Whether to add the area to the one they work in, instead of moving them there
     * @param WorkStation|null $leave When stopping, the only area they stop working in, rather than all of them
     * @throws InvalidArgumentException Thrown when combining areas other than prep and cooking
     */
    public function assignEmployee(Employee $employee, ?WorkStation $station, bool $combine = false, ?WorkStation $leave = null): void
    {
        $combinable = [WorkStation::PREP, WorkStation::COOKING];
        if ($combine && $station !== null && $employee->getStations() !== []) {
            $working = array_filter($employee->getStations(), fn (WorkStation $area) => !in_array($area, $combinable, true));
            if (!in_array($station, $combinable, true) || $working !== []) {
                throw new InvalidArgumentException('Only prep and cooking can be worked together');
            }
        }

        DB::transaction(function () use ($employee, $station, $combine, $leave) {
            Table::where('employee_uuid', $employee->uuid)->update(['employee_uuid' => null]);

            if ($station === null) {
                $employee->setStations($leave !== null ? array_filter($employee->getStations(), fn (WorkStation $area) => $area !== $leave) : []);
            } else {
                $employee->setStations($combine ? [...$employee->getStations(), $station] : [$station]);
            }
            $employee->save();
            $this->dropTableCleaning($employee);
            $this->releaseTrips($employee);
        });
    }

    /**
     * Has an employee wait a table, taking its orders, which takes them out of their work area. An employee can wait
     * several tables, while a table has a single waiter. Without an employee, the table is left without a waiter
     * @param Table $table The table
     * @param Employee|null $employee The employee, or null to leave the table without a waiter
     */
    public function assignWaiter(Table $table, ?Employee $employee): void
    {
        DB::transaction(function () use ($table, $employee) {
            if ($employee !== null) {
                $employee->setStations([]);
                $employee->save();
                $this->dropTableCleaning($employee);
                $this->releaseTrips($employee);
            }

            $table->employee_uuid = $employee?->uuid;
            $table->save();
        });
    }

    /**
     * Drops the tables queued for an employee to clean when they no longer clean tables
     * @param Employee $employee The employee
     */
    private function dropTableCleaning(Employee $employee): void
    {
        if (!$employee->worksAt(WorkStation::TABLE_CLEANING)) {
            Work::where('station', WorkStation::TABLE_CLEANING->value)->where('employee_uuid', $employee->uuid)->delete();
        }
    }

    /**
     * Gives the trips a helper took over back to the waiters of their tables once they stop helping
     * @param Employee $employee The employee
     */
    private function releaseTrips(Employee $employee): void
    {
        if (!$employee->worksAt(WorkStation::SERVING)) {
            Work::where('station', WorkStation::WAITING->value)->where('employee_uuid', $employee->uuid)->update(['employee_uuid' => null]);
        }
    }

    //| Prep

    /**
     * Queues a planned meal to be prepped in the prep area. A recipe without prep time is prepped straight away
     * @param Restaurant $restaurant The restaurant
     * @param Meal $meal The meal
     * @throws InvalidArgumentException Thrown when the meal isn't planned, or is already queued
     */
    public function queuePrep(Restaurant $restaurant, Meal $meal): void
    {
        if ($meal->status !== Meal::STATUS_PLANNED) {
            throw new InvalidArgumentException('Only planned meals can be prepped');
        }

        if (Work::where('meal_uuid', $meal->uuid)->whereColumn('progress', '<', 'work')->exists()) {
            throw new InvalidArgumentException($meal->getRecipe()->name . ' is already queued for prep');
        }

        DB::transaction(function () use ($restaurant, $meal) {
            $minutes = $meal->getRecipe()->prep_time;
            if ($minutes <= 0) {
                $this->kitchenService->finishPrep($restaurant, $meal);
                return;
            }

            $this->workQueueService->createJob($restaurant, WorkStation::PREP, $minutes, meal: $meal);
        });
    }

    /**
     * Queues an ingredient to be converted in the prep area, taking it from the stacks closest to expiring first.
     * What it becomes goes in the pile once done, straight away when converting takes no time
     * @param Restaurant $restaurant The restaurant
     * @param Conversion $conversion The conversion
     * @param float $amount How much of the input to convert
     * @throws InvalidArgumentException Thrown when it would make nothing, or too little of the input is stored
     */
    public function queueConversion(Restaurant $restaurant, Conversion $conversion, float $amount): void
    {
        $amount = round($amount, 2);
        $output = $conversion->getOutputFor($amount);
        if ($output <= 0) {
            throw new InvalidArgumentException('Too little to convert');
        }

        DB::transaction(function () use ($restaurant, $conversion, $amount, $output) {
            $consumed = $this->inventoryService->takeForCooking($restaurant, $conversion->Input, $amount);

            $minutes = round($amount * $conversion->minutes, 2);
            if ($minutes <= 0) {
                $this->inventoryService->addToPile($restaurant, $conversion->Output, $output);
                return;
            }

            $job = $this->workQueueService->createJob($restaurant, WorkStation::PREP, $minutes);
            $job->input_uuid = $conversion->input_uuid;
            $job->input_amount = $amount;
            $job->output_uuid = $conversion->output_uuid;
            $job->output_amount = $output;
            $job->consumed = $consumed;
            $job->save();
        });
    }

    /**
     * Cancels a conversion that isn't done yet, putting the ingredients it took back where they came from
     * @param Restaurant $restaurant The restaurant
     * @param Work $job The conversion's job
     * @throws InvalidArgumentException Thrown when the job isn't a conversion, or is already done
     */
    public function cancelConversion(Restaurant $restaurant, Work $job): void
    {
        if ($job->output_uuid === null) {
            throw new InvalidArgumentException('Only conversions can be cancelled');
        }

        if ($job->isFinished()) {
            throw new InvalidArgumentException('This conversion is already done');
        }

        DB::transaction(function () use ($restaurant, $job) {
            $this->inventoryService->putBack($restaurant, $job->consumed ?? []);
            $job->delete();

            $this->workQueueService->clearIfDone($restaurant, WorkStation::PREP);
        });
    }

    //| Cleaning

    /**
     * Queues dirty pieces of a piece of equipment to be cleaned in the cleaning area. Equipment without cleaning time
     * is cleaned straight away
     * @param Restaurant $restaurant The restaurant
     * @param Equipment $equipment The equipment
     * @param int $amount How many pieces to clean
     * @throws InvalidArgumentException Thrown when fewer pieces are dirty and not yet queued
     */
    public function queueCleaning(Restaurant $restaurant, Equipment $equipment, int $amount): void
    {
        DB::transaction(function () use ($restaurant, $equipment, $amount) {
            $equipment = Equipment::where('uuid', $equipment->uuid)->lockForUpdate()->first();
            $available = $this->getUnqueuedDirty($equipment);
            if ($amount < 1 || $amount > $available) {
                throw new InvalidArgumentException(sprintf('Only %d %s left to clean', $available, $equipment->name));
            }

            $this->queueEquipment($restaurant, $equipment, $amount);
        });
    }

    /**
     * Queues every dirty piece of equipment that isn't queued yet to be cleaned
     * @param Restaurant $restaurant The restaurant
     * @return int How many pieces were queued
     * @throws InvalidArgumentException Thrown when nothing is left to clean
     */
    public function queueAllCleaning(Restaurant $restaurant): int
    {
        return DB::transaction(function () use ($restaurant) {
            $dirty = Equipment::where('restaurant_uuid', $restaurant->uuid)->where('amount_dirty', '>', 0)
                ->orderBy('name')->lockForUpdate()->get();

            $pieces = 0;
            foreach ($dirty as $equipment) {
                $available = $this->getUnqueuedDirty($equipment);
                if ($available > 0) {
                    $this->queueEquipment($restaurant, $equipment, $available);
                    $pieces += $available;
                }
            }

            if ($pieces === 0) {
                throw new InvalidArgumentException('Nothing left to clean');
            }

            return $pieces;
        });
    }

    /**
     * Has a piece of equipment cleaned next, queuing its dirty pieces that aren't queued yet
     * @param Restaurant $restaurant The restaurant
     * @param Equipment $equipment The equipment
     * @throws InvalidArgumentException Thrown when none of it is left to clean
     */
    public function prioritizeCleaning(Restaurant $restaurant, Equipment $equipment): void
    {
        DB::transaction(function () use ($restaurant, $equipment) {
            $equipment = Equipment::where('uuid', $equipment->uuid)->lockForUpdate()->first();
            $available = $this->getUnqueuedDirty($equipment);
            if ($available > 0) {
                $this->queueEquipment($restaurant, $equipment, $available);
            }

            $job = Work::where('station', WorkStation::CLEANING->value)->where('equipment_uuid', $equipment->uuid)
                ->whereColumn('progress', '<', 'work')->orderBy('order')->orderBy('created_at')->first();
            if ($job === null) {
                throw new InvalidArgumentException(sprintf('No %s left to clean', $equipment->name));
            }

            $this->prioritize($job);
        });
    }

    /**
     * Queues the equipment with the fewest clean pieces left once cleaners have nothing queued, so they never stand idle
     * while something is dirty
     * @param Restaurant $restaurant The restaurant
     * @param Collection<Employee>|null $employees The restaurant's employees, when already known
     */
    public function queueNextCleaning(Restaurant $restaurant, ?Collection $employees = null): void
    {
        $employees ??= Employee::where('restaurant_uuid', $restaurant->uuid)->get();
        if ($this->workQueueService->getCleaners($employees) === []) {
            return;
        }

        DB::transaction(function () use ($restaurant) {
            // Locked, so two requests at once can't both find the queue empty
            Restaurant::where('uuid', $restaurant->uuid)->lockForUpdate()->first();
            if ($this->workQueueService->getQueue($restaurant, WorkStation::CLEANING)->isNotEmpty()) {
                return;
            }

            $dirty = Equipment::where('restaurant_uuid', $restaurant->uuid)->where('amount_dirty', '>', 0)->lockForUpdate()->get()
                ->sortBy([fn (Equipment $a, Equipment $b) => $this->equipmentService->getCleanAmount($a) <=> $this->equipmentService->getCleanAmount($b),
                    fn (Equipment $a, Equipment $b) => $a->name <=> $b->name]);

            // Equipment that cleans in no time is cleaned straight away, after which the next is looked at
            foreach ($dirty as $equipment) {
                $this->queueEquipment($restaurant, $equipment, $equipment->amount_dirty);
                if ($equipment->getCleaningTime() > 0) {
                    return;
                }
            }
        });
    }

    /**
     * Queues pieces of equipment to be cleaned, or cleans them straight away when cleaning takes no time
     * @param Restaurant $restaurant The restaurant
     * @param Equipment $equipment The equipment, locked
     * @param int $amount How many pieces
     */
    private function queueEquipment(Restaurant $restaurant, Equipment $equipment, int $amount): void
    {
        // Cleaning times can be fractions of a minute, and work is kept with two decimals
        $minutes = round($equipment->getCleaningTime() * $amount, 2);
        if ($minutes <= 0) {
            $equipment->amount_dirty = max(0, $equipment->amount_dirty - $amount);
            $equipment->save();
            return;
        }

        // Each piece is a job of its own, as a piece is cleaned by a single cleaner
        for ($piece = 0; $piece < $amount; $piece++) {
            $this->workQueueService->createJob($restaurant, WorkStation::CLEANING, round($equipment->getCleaningTime(), 2), equipment: $equipment);
        }
    }

    /**
     * Gets how many dirty pieces of a piece of equipment aren't queued to be cleaned yet
     * @param Equipment $equipment The equipment
     * @return int How many pieces
     */
    private function getUnqueuedDirty(Equipment $equipment): int
    {
        $queued = (int) Work::where('equipment_uuid', $equipment->uuid)->whereColumn('progress', '<', 'work')->sum('amount');
        return max(0, $equipment->amount_dirty - $queued);
    }

    //| Tables

    /**
     * Queues a table to be cleaned by an employee, after the tables they have queued already. Cleaning takes a while for
     * every seat at the table, at the cleaning skill of the employee, after which the table is clean until a group is
     * seated there
     * @param Restaurant $restaurant The restaurant
     * @param Table $table The table
     * @param Employee $employee The employee, who cleans tables
     * @throws InvalidArgumentException Thrown when the employee doesn't clean tables, customers are seated at the table
     *                                  or on their way there, or the table is queued for cleaning already
     */
    public function queueTableCleaning(Restaurant $restaurant, Table $table, Employee $employee): void
    {
        if (!$employee->worksAt(WorkStation::TABLE_CLEANING) || $employee->cleaning_skill <= 0) {
            throw new InvalidArgumentException($employee->name . ' doesn\'t clean tables');
        }

        DB::transaction(function () use ($restaurant, $table, $employee) {
            if (Customer::where('table_uuid', $table->uuid)->exists() || Work::where('table_uuid', $table->uuid)->whereNotNull('customer_uuid')->exists()) {
                throw new InvalidArgumentException($table->name . ' has customers');
            }

            if (Work::where('station', WorkStation::TABLE_CLEANING->value)->where('table_uuid', $table->uuid)->exists()) {
                throw new InvalidArgumentException($table->name . ' is already queued for cleaning');
            }

            $this->workQueueService->createJob($restaurant, WorkStation::TABLE_CLEANING, self::CLEANING_MINUTES_PER_SEAT * $table->capacity, table: $table, employee: $employee);
        });
    }

    //| Waiting

    /**
     * Has the waiter of a table take an order there, which takes them a while for everyone in the group. An order taken
     * in no time is open straight away
     * @param Restaurant $restaurant The restaurant
     * @param Order $order The order being taken, which is taking until the waiter is done
     * @param Table $table The table
     * @param float $minutes How long taking it takes
     */
    public function queueOrderTaking(Restaurant $restaurant, Order $order, Table $table, float $minutes): void
    {
        if ($minutes <= 0) {
            $this->workQueueService->finishTakingOrder($order, $restaurant->getNow());
            return;
        }

        $this->workQueueService->createJob($restaurant, WorkStation::WAITING, $minutes, table: $table, order: $order);
    }

    /**
     * Has the waiter of a table take the bill of an order there, which takes them a while for everyone in the group
     * @param Restaurant $restaurant The restaurant
     * @param Order $order The order whose bill is taken
     * @param Table $table The table
     * @param float $minutes How long taking it takes
     */
    public function queueBilling(Restaurant $restaurant, Order $order, Table $table, float $minutes): void
    {
        $this->workQueueService->createJob($restaurant, WorkStation::WAITING, $minutes, table: $table, order: $order, billing: true);
    }

    /**
     * Has the waiter of a table seat a customer there, walking them over from the entrance. The customer stays at the
     * entrance until the waiter is done, while their seat is kept for them. Seating them again calls this off first
     * @param Restaurant $restaurant The restaurant
     * @param Customer $customer The customer
     * @param Table $table The table, which has a waiter
     * @param int $seat The seat at the table
     * @param int|null $group The group of the table to seat them in, which is where they sit already or the first one
     *                        there by default
     * @throws InvalidArgumentException Thrown when the seat does not exist or is already taken
     */
    public function queueSeating(Restaurant $restaurant, Customer $customer, Table $table, int $seat, ?int $group = null): void
    {
        DB::transaction(function () use ($restaurant, $customer, $table, $seat, $group) {
            $this->floorService->assertSeatFree($customer, $table, $seat);
            Work::where('customer_uuid', $customer->uuid)->delete();
            $this->floorService->cancelCleaning($table);

            $group ??= $customer->table_uuid === $table->uuid ? $customer->table_group : $this->floorService->getFirstGroup($table);
            $this->workQueueService->createJob($restaurant, WorkStation::WAITING, self::SEATING_MINUTES, table: $table, customer: $customer, seat: $seat, group: $group);
        });
    }

    /**
     * Has the waiter of a table bring a plated portion there. The portion counts as served once they arrive. A trip
     * the waiter hasn't set out on yet takes the portion along, up to the waiter's capacity, without taking longer
     * @param Restaurant $restaurant The restaurant
     * @param ServedMeal $plate The plated portion, already set aside for the order entry it is brought for
     * @param Table $table The table
     * @param float $minutes How long bringing it takes
     */
    public function queueDelivery(Restaurant $restaurant, ServedMeal $plate, Table $table, float $minutes): void
    {
        if ($minutes <= 0) {
            $this->workQueueService->finishDelivery($plate, $restaurant->getNow());
            return;
        }

        // Plates still being plated go on trips of their own, so a plate that is ready never waits for them
        $trip = $plate->isPlated() ? $this->findTripWithRoom($table) : null;
        $this->workQueueService->createJob(
            $restaurant, WorkStation::WAITING, $trip !== null ? 0 : $minutes, table: $table, plate: $plate, carrier: $trip,
        );
    }

    /**
     * Finds the first trip with plates to the table that the waiter hasn't set out on, with room left to carry another
     * @param Table $table The table
     * @return Work|null The job of the trip, or null when every trip is under way or full
     */
    private function findTripWithRoom(Table $table): ?Work
    {
        $capacity = Employee::where('uuid', $table->employee_uuid)->value('capacity') ?? Employee::DEFAULT_CAPACITY;

        return Work::where('station', WorkStation::WAITING->value)
            ->where('table_uuid', $table->uuid)
            ->whereNotNull('served_meal_uuid')
            ->whereNull('carrier_uuid')
            ->whereNull('employee_uuid')
            ->where('clearing', false)
            ->where('work', '>', 0)
            ->where('progress', 0)
            ->withCount('Carried')
            ->orderBy('order')
            ->orderBy('created_at')
            ->get()
            ->first(fn (Work $trip) => $trip->carried_count + 1 < $capacity);
    }

    /**
     * Moves a job to the front of its queue, so it is worked on next. Cleaning moves every piece of the equipment
     * still to clean along with it, keeping them in order
     * @param Work $job The job
     */
    public function prioritize(Work $job): void
    {
        $jobs = collect([$job]);
        // The plates on a trip stay together, sharing one place in the queue
        $together = false;
        if ($job->station === WorkStation::CLEANING && $job->equipment_uuid !== null) {
            $jobs = Work::where('station', WorkStation::CLEANING->value)->where('equipment_uuid', $job->equipment_uuid)
                ->whereColumn('progress', '<', 'work')->orderBy('order')->orderBy('created_at')->get();
        } elseif ($job->station === WorkStation::WAITING && ($job->carrier_uuid !== null || $job->Carried()->exists())) {
            $trip = $job->Carrier ?? $job;
            $jobs = collect([$trip])->merge($trip->Carried);
            $together = true;
        }

        DB::transaction(function () use ($job, $jobs, $together) {
            $first = (int) Work::where('restaurant_uuid', $job->restaurant_uuid)->where('station', $job->station->value)->min('order');
            foreach ($jobs->values() as $index => $moved) {
                $moved->order = $together ? $first - 1 : $first - $jobs->count() + $index;
                $moved->save();
            }
        });
    }

    //| Clock

    /**
     * Moves the restaurant's time forward, passing midnight into the next date if needed, with the work areas getting
     * work done in the meantime
     * @param Restaurant $restaurant The restaurant
     * @param int $minutes How many minutes to move forward
     */
    public function advanceTime(Restaurant $restaurant, int $minutes): void
    {
        DB::transaction(function () use ($restaurant, $minutes) {
            $this->doWork($restaurant, $minutes);

            $date = $restaurant->date->format('Y-m-d');
            $restaurant->setNow($restaurant->getNow()->addMinutes($minutes));
            $restaurant->save();
            // Supply orders arrive when the clock passes midnight onto their day
            if ($restaurant->date->format('Y-m-d') !== $date) $this->supplyOrderService->deliverDue($restaurant);
            $this->guestlistService->admitArrivals($restaurant);
        });
    }

    /**
     * Sets the restaurant's time on its current date. Moving it forward gets work done in the meantime, while
     * turning it back undoes none
     * @param Restaurant $restaurant The restaurant
     * @param string $time The time as H:i
     */
    public function setTime(Restaurant $restaurant, string $time): void
    {
        $now = $restaurant->getNow();
        $target = Carbon::parse($now->format('Y-m-d') . ' ' . $time);
        $minutes = intdiv($target->getTimestamp() - $now->getTimestamp(), 60);

        DB::transaction(function () use ($restaurant, $target, $minutes) {
            $this->doWork($restaurant, $minutes);

            $restaurant->setNow($target);
            $restaurant->save();
            $this->guestlistService->admitArrivals($restaurant);
        });
    }

    //| Doing work

    /**
     * Gets work done in every work area over a stretch of time. Each area works through its queue in order at the
     * combined speed of its employees, carrying time left over from a finished job on to the next
     * @param Restaurant $restaurant The restaurant
     * @param float $minutes How many minutes pass
     */
    private function doWork(Restaurant $restaurant, float $minutes): void
    {
        if ($minutes <= 0) {
            return;
        }

        $employees = Employee::where('restaurant_uuid', $restaurant->uuid)->with('Tables')->get();
        $start = $restaurant->getNow();
        $end = $start->copy()->addSeconds((int) round($minutes * 60));

        // How well the tables are waited is counted over the time they are waited, by who waits them as it starts
        $this->satisfactionService->trackService($restaurant, $employees, $minutes);

        // Meals in a cooker cook on by themselves, at the speed of their cooker, equipment and boosts, with a cook looking
        // after them for the best quality. Meals the cooks finish moving into a cooker start cooking from that moment
        $cooked = $start;
        foreach ($this->movingService->plan($restaurant, $minutes, $start) as [$movedAt, $move]) {
            if ($movedAt->gt($cooked)) {
                $this->boostService->advanceCooking($restaurant, $cooked, $movedAt);
                $cooked = $movedAt;
            }
            $this->movingService->finish($this->boostService, $move, $movedAt);
        }
        if ($end->gt($cooked)) {
            $this->boostService->advanceCooking($restaurant, $cooked, $end);
        }

        foreach (WorkStation::areas() as $station) {
            if ($station === WorkStation::CLEANING) {
                $this->doCleaning($restaurant, $employees, $minutes, $start);
                continue;
            }

            $speed = $this->workQueueService->getSpeed($employees, $station);
            if ($speed <= 0) {
                continue;
            }

            $this->doPrep($restaurant, $speed, $start, $end);
            $this->workQueueService->clearIfDone($restaurant, $station);
        }

        $helpers = $this->helpService->getHelpers($employees);
        if ($helpers->isNotEmpty() || $this->platingService->hasQueue($restaurant)) {
            $this->doSteppedWork($restaurant, $employees, $helpers, $minutes, $start);
        } else {
            // After the cleaning of equipment, which counts those without a table to clean as cleaners
            $this->doTableCleaning($restaurant, $employees, $minutes, $start);

            foreach ($this->workQueueService->getWaiters($employees) as $waiter) {
                $this->doWaiting($waiter, $minutes, $start);
            }
        }

        $this->consumptionService->advance($restaurant, $start, $minutes);
    }

    /**
     * Gets plating, the cleaning of tables and the waiting done in short steps, as plated portions are done at the end
     * of a step, and helpers take over what the waiters have no room for at the moment it is queued, and the waiter
     * works on with what is left. Whoever plates in a step has no time left to help in it
     * @param Restaurant $restaurant The restaurant
     * @param Collection<Employee> $employees The restaurant's employees, with their tables
     * @param Collection<Employee> $helpers The employees working in the serving area
     * @param float $minutes How many minutes pass
     * @param Carbon $start When the stretch of time started, in the restaurant's time
     */
    private function doSteppedWork(Restaurant $restaurant, Collection $employees, Collection $helpers, float $minutes, Carbon $start): void
    {
        $waiters = $this->workQueueService->getWaiters($employees);
        $cleaners = $employees->filter(fn (Employee $employee) => $employee->worksAt(WorkStation::TABLE_CLEANING));

        for ($done = 0.0; $done < $minutes; $done += self::HELP_STEP_MINUTES) {
            $step = min(self::HELP_STEP_MINUTES, $minutes - $done);
            $at = $start->copy()->addSeconds((int) round($done * 60));

            $plating = $this->platingService->advance($restaurant, $employees, $step, $at);
            $free = $helpers->reject(fn (Employee $helper) => in_array($helper->uuid, $plating, true))->values();

            $this->helpService->assignTrips($free, $waiters);
            $this->doTableCleaning($restaurant, $employees, $step, $at, $this->helpService->getCleaningBoosts($free, $cleaners));

            foreach ($waiters as $waiter) {
                $this->doWaiting($waiter, $step, $at);
            }
            foreach ($free as $helper) {
                $this->doTrips(fn () => $this->workQueueService->getHelperQueue($helper), $step, $at);
            }
        }
    }

    /**
     * Gets prep done over a stretch of time. Everyone at prep works on the first job in the queue together, at their
     * combined speed times the job's own speed, which depends on the equipment and boosts of its meal. As boosts run
     * out partway through, the time is worked through in stretches between those moments
     * @param Restaurant $restaurant The restaurant
     * @param float $speed The combined speed of the employees at prep
     * @param Carbon $start When the stretch of time started, in the restaurant's time
     * @param Carbon $end When it ends
     */
    private function doPrep(Restaurant $restaurant, float $speed, Carbon $start, Carbon $end): void
    {
        $boosts = $this->boostService->getBoosts($restaurant, $start);
        $queue = $this->workQueueService->getQueue($restaurant, WorkStation::PREP)->values();
        $index = 0;
        $at = $start->copy();

        foreach ([...$this->boostService->getBoundaries($boosts, $start, $end), $end] as $until) {
            while ($index < $queue->count() && $at->lt($until)) {
                $job = $queue[$index];
                $rate = $speed * $this->workQueueService->getJobSpeed($job, $at, $boosts);
                $needed = $job->getRemaining() / $rate;
                $available = ($until->getTimestamp() - $at->getTimestamp()) / 60;

                if ($needed > $available) {
                    $job->progress = round($job->progress + $available * $rate, 2);
                    $job->save();
                    $at = $until->copy();
                    break;
                }

                // The job finished partway through, once the work before it and its own was done
                $at = $at->copy()->addSeconds((int) round($needed * 60));
                $this->workQueueService->finishJob($restaurant, $job, $at);
                $index++;
            }

            $at = $until->copy();
        }
    }

    /**
     * Gets cleaning done over a stretch of time, each cleaner on their own piece at their own speed
     * @param Restaurant $restaurant The restaurant
     * @param Collection<Employee> $employees The restaurant's employees
     * @param float $minutes How many minutes pass
     * @param Carbon $start When the stretch of time started, in the restaurant's time
     */
    private function doCleaning(Restaurant $restaurant, Collection $employees, float $minutes, Carbon $start): void
    {
        $this->queueNextCleaning($restaurant, $employees);

        $queue = $this->workQueueService->getQueue($restaurant, WorkStation::CLEANING);
        $schedule = $this->workQueueService->scheduleCleaning($restaurant, $queue, $this->workQueueService->getCleaners($employees), $start, $minutes);

        foreach ($queue as $job) {
            if (isset($schedule['finished'][$job->uuid])) {
                $this->workQueueService->finishJob($restaurant, $job, $start->copy()->addSeconds((int) round($schedule['finished'][$job->uuid] * 60)));
            } elseif (isset($schedule['progress'][$job->uuid])) {
                $job->progress = round($job->progress + $schedule['progress'][$job->uuid], 2);
                $job->save();
            }
        }

        $this->workQueueService->clearIfDone($restaurant, WorkStation::CLEANING);
    }

    /**
     * Has each employee cleaning tables work through their queue one table at a time, at their cleaning skill, over a
     * stretch of time
     * @param Restaurant $restaurant The restaurant
     * @param Collection<Employee> $employees The restaurant's employees
     * @param float $minutes How many minutes pass
     * @param Carbon $start When the stretch of time started, in the restaurant's time
     * @param array<string, float> $boosts The cleaning skill helpers add to a cleaner, keyed by their uuid
     */
    private function doTableCleaning(Restaurant $restaurant, Collection $employees, float $minutes, Carbon $start, array $boosts = []): void
    {
        foreach ($employees->filter(fn (Employee $employee) => $employee->worksAt(WorkStation::TABLE_CLEANING) && $employee->cleaning_skill > 0) as $cleaner) {
            // The work they get done, which goes faster than the minutes with a high cleaning skill
            $speed = $cleaner->cleaning_skill + ($boosts[$cleaner->uuid] ?? 0.0);
            $budget = $minutes * $speed;
            $done = 0.0;

            while ($budget > 0 && ($job = $this->workQueueService->getTableQueue($cleaner)->first()) !== null) {
                $remaining = $job->getRemaining();
                if ($budget < $remaining) {
                    $job->progress = round($job->progress + $budget, 2);
                    $job->save();
                    break;
                }

                $budget = round($budget - $remaining, 4);
                $done += $remaining / $speed;
                $this->workQueueService->finishTableCleaning($restaurant, $job, $cleaner, $start->copy()->addSeconds((int) round($done * 60)));
            }
        }
    }

    /**
     * Has a waiter work through the jobs of their tables one at a time, at normal speed, over a stretch of time
     * @param Employee $waiter The waiter, with their tables
     * @param float $minutes How many minutes pass
     * @param Carbon $start When the stretch of time started, in the restaurant's time
     */
    private function doWaiting(Employee $waiter, float $minutes, Carbon $start): void
    {
        $tables = $waiter->Tables->pluck('uuid')->all();
        $this->doTrips(fn () => $this->workQueueService->getWaitingQueue($tables), $minutes, $start);
    }

    /**
     * Works through a queue of waiting jobs one at a time, at normal speed, over a stretch of time
     * @param callable $queue Gets the queue of jobs, which is looked up again after every job
     * @param float $minutes How many minutes pass
     * @param Carbon $start When the stretch of time started, in the restaurant's time
     */
    private function doTrips(callable $queue, float $minutes, Carbon $start): void
    {
        $budget = $minutes;
        $done = 0.0;

        // The queue is looked up again after every job, as finishing one can add the next, such as taking the order of
        // a customer who was just seated
        while (($job = $queue()->first()) !== null) {
            $remaining = $job->getRemaining();
            if ($budget < $remaining) {
                $job->progress = round($job->progress + $budget, 2);
                $job->save();
                break;
            }

            $budget = round($budget - $remaining, 4);
            $done += $remaining;
            $this->workQueueService->finishWaitingJob($job, $start->copy()->addSeconds((int) round($done * 60)));
        }
    }
}
