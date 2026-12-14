<?php

namespace App\Service\DnD\Restaurant;

use App\Enum\DnD\Restaurant\WorkStation;
use App\Models\DnD\Restaurant\Employee;
use App\Models\DnD\Restaurant\Meal;
use App\Models\DnD\Restaurant\Restaurant;
use App\Models\DnD\Restaurant\Work;
use Illuminate\Database\Eloquent\Collection;

/**
 * Describes the staff and the work areas as shown during service: who is doing what, and how far along each queue is
 */
class WorkStateService
{
    public function __construct(
        private readonly WorkQueueService $workQueueService,
        private readonly HelpService $helpService,
        private readonly BoostService $boostService,
    ) {
    }

    /**
     * Describes the staff and the work areas: each employee with the task they are on, and each area with its speed,
     * how far along its queue is in total, and the jobs still to do, each with its own progress and how many minutes
     * are left until it is done
     * @param Restaurant $restaurant The restaurant
     * @return array The employees and the work areas
     */
    public function describe(Restaurant $restaurant): array
    {
        $employees = Employee::where('restaurant_uuid', $restaurant->uuid)->with(['Tables', 'Player'])->orderBy('name')->get();
        $helpers = $this->helpService->getHelpers($employees);
        $cleaners = $employees->filter(fn (Employee $employee) => $employee->worksAt(WorkStation::TABLE_CLEANING));
        $helped = $this->helpService->getCleaningBoosts($helpers, $cleaners);
        $teams = $this->helpService->getCleaningHelpers($helpers, $cleaners);
        $waiting = $this->describeWaiting($restaurant, $employees, $helpers, $teams);

        $stations = [];
        $tasks = [
            WorkStation::TABLE_CLEANING->value => WorkStation::TABLE_CLEANING->label() . ' (idle)',
            WorkStation::SERVING->value => WorkStation::SERVING->label() . ' (idle)',
        ];
        $employeeTasks = $waiting['tasks'];
        foreach (WorkStation::areas() as $station) {
            $speed = $this->workQueueService->getSpeed($employees, $station);
            $all = $this->workQueueService->getQueue($restaurant, $station, lock: false, withFinished: true);
            $queue = $all->filter(fn (Work $job) => !$job->isFinished())->values();
            $totalWork = $all->sum('work');

            $tasks[$station->value] = $queue->isNotEmpty()
                ? $this->describeTask($queue->first())
                : $station->label() . ' (idle)';

            // When each job is done, in minutes from now, or null while nobody works in the area
            $finishedAt = [];
            if ($station === WorkStation::CLEANING) {
                $schedule = $this->workQueueService->scheduleCleaning($restaurant, $queue, $this->workQueueService->getCleaners($employees), $restaurant->getNow(), null);
                $finishedAt = $schedule['finished'];
                foreach ($schedule['assigned'] as $cleanerUuid => $job) {
                    $employeeTasks[$cleanerUuid] = $this->describeTask($job);
                }

                // Cleaners work on their own piece, so those without one have nothing to do
                $tasks[$station->value] = $station->label() . ' (idle)';
            } elseif ($speed > 0) {
                // Prep counts up through the queue, as each meal waits for the ones before it, each at its own speed
                $now = $restaurant->getNow();
                $boosts = $this->boostService->getBoosts($restaurant, $now);
                $before = 0.0;
                foreach ($queue as $job) {
                    $before += $job->getRemaining() / $this->workQueueService->getJobSpeed($job, $now, $boosts);
                    $finishedAt[$job->uuid] = $before / $speed;
                }
            }

            $stations[$station->value] = [
                'speed' => $speed,
                // Null while there is nothing to do
                'progress' => $queue->isNotEmpty() && $totalWork > 0 ? round($all->sum('progress') / $totalWork, 4) : null,
                'jobs' => $queue->map(fn (Work $job) => [
                    'uuid' => $job->uuid,
                    'meal_uuid' => $job->meal_uuid,
                    'equipment_uuid' => $job->equipment_uuid,
                    // A conversion: how much of which ingredient becomes how much of which
                    'conversion' => $job->output_uuid !== null ? [
                        'input_name' => $job->Input?->name,
                        'input_amount' => $job->input_amount,
                        'output_name' => $job->Output?->name,
                        'output_amount' => $job->output_amount,
                    ] : null,
                    'amount' => $job->amount,
                    'work' => $job->work,
                    'progress' => $this->getProgress($job),
                    'minutes_left' => isset($finishedAt[$job->uuid]) ? Minutes::display($finishedAt[$job->uuid]) : null,
                ])->values()->all(),
            ];
        }

        // Employees with tables to clean are busy with those, while the others clean equipment as scheduled above
        $tables = $this->describeTableCleaning($employees, $helped, $teams);
        $employeeTasks = array_merge($employeeTasks, $tables['tasks']);

        return [
            'employees' => $employees->map(fn (Employee $employee) => [
                'uuid' => $employee->uuid,
                'name' => $employee->name,
                'icon' => $employee->icon !== null ? asset('img/' . $employee->icon) : null,
                'station' => $employee->station?->value,
                // Every area they work in, which can be prep and cooking together
                'stations' => $employee->stations ?? [],
                // The player controlling the employee, if any
                'player_uuid' => $employee->player_uuid,
                'player_name' => $employee->Player?->username,
                // The tables the employee waits, when they wait tables rather than work in a work area
                'tables' => $employee->Tables->pluck('uuid')->values()->all(),
                'task' => $this->describeEmployeeTask($employee, $tasks, $employeeTasks),
            ])->values()->all(),
            'stations' => $stations,
            'waiting' => $waiting['jobs'],
            'table_cleaning' => $tables['jobs'],
        ];
    }

    /**
     * Lists when the jobs of prepping and waiting are done: orders taken, plates served and plates taken away
     * @param Restaurant $restaurant The restaurant
     * @return array The events, each with a label and the moment it happens at, in the restaurant's time
     */
    public function getEvents(Restaurant $restaurant): array
    {
        $now = $restaurant->getNow();
        $employees = Employee::where('restaurant_uuid', $restaurant->uuid)->with('Tables')->get();
        $helpers = $this->helpService->getHelpers($employees);
        $boosts = $this->getCleaningBoosts($employees, $helpers);
        $events = [];

        $speed = $this->workQueueService->getSpeed($employees, WorkStation::PREP);
        if ($speed > 0) {
            $boosts = $this->boostService->getBoosts($restaurant, $now);
            $before = 0.0;
            foreach ($this->workQueueService->getQueue($restaurant, WorkStation::PREP, lock: false) as $job) {
                $before += $job->getRemaining() / $this->workQueueService->getJobSpeed($job, $now, $boosts);
                $events[] = ['label' => $this->describeEvent($job), 'at' => $now->copy()->addSeconds((int) ceil($before / $speed * 60))];
            }
        }

        foreach ($employees->filter(fn (Employee $employee) => $employee->worksAt(WorkStation::TABLE_CLEANING) && $employee->cleaning_skill > 0) as $cleaner) {
            $before = 0.0;
            foreach ($this->workQueueService->getTableQueue($cleaner, lock: false) as $job) {
                $before += $job->getRemaining() / ($cleaner->cleaning_skill + ($boosts[$cleaner->uuid] ?? 0.0));
                $events[] = ['label' => $this->describeEvent($job), 'at' => $now->copy()->addSeconds((int) ceil($before * 60))];
            }
        }

        foreach ($this->workQueueService->getWaiters($employees) as $waiter) {
            $before = 0.0;
            foreach ($this->workQueueService->getWaitingQueue($waiter->Tables->pluck('uuid')->all(), lock: false) as $job) {
                $before += $job->getRemaining();
                // Plates carried along arrive with their trip
                if ($job->carrier_uuid !== null) continue;

                $events[] = ['label' => $this->describeEvent($job), 'at' => $now->copy()->addSeconds((int) ceil($before * 60))];
            }
        }

        foreach ($helpers as $helper) {
            $before = 0.0;
            foreach ($this->workQueueService->getHelperQueue($helper, lock: false) as $job) {
                $before += $job->getRemaining();
                if ($job->carrier_uuid !== null) continue;

                $events[] = ['label' => $this->describeEvent($job), 'at' => $now->copy()->addSeconds((int) ceil($before * 60))];
            }
        }

        return $events;
    }

    /**
     * Gets how much faster each cleaner of tables cleans with the help of the helpers
     * @param Collection<Employee> $employees The restaurant's employees
     * @param Collection<Employee> $helpers The employees working in the serving area
     * @return array<string, float> The cleaning skill added to each cleaner, keyed by their uuid
     */
    private function getCleaningBoosts(Collection $employees, Collection $helpers): array
    {
        return $this->helpService->getCleaningBoosts($helpers, $employees->filter(fn (Employee $employee) => $employee->worksAt(WorkStation::TABLE_CLEANING)));
    }

    /**
     * Describes what happens when a job is done, such as "Stew finishes prepping", "Order taken at Booth" or "Stew taken away from Booth"
     * @param Work $job The job
     * @return string The description
     */
    private function describeEvent(Work $job): string
    {
        $table = $job->Table?->name ?? 'a table';

        return match (true) {
            $job->output_uuid !== null => sprintf('%s converted', $job->Input?->name ?? 'Ingredients'),
            $job->station === WorkStation::PREP => ($job->Meal?->Recipe?->name ?? 'A meal') . ' finishes prepping',
            $job->station === WorkStation::TABLE_CLEANING => $table . ' cleaned',
            $job->clearing => sprintf('%s taken away from %s', $this->describePlates($job), $table),
            $job->billing => 'Bill taken at ' . $table,
            $job->order_uuid !== null => 'Order taken at ' . $table,
            $job->customer_uuid !== null => sprintf('%s seated at %s', $job->Customer?->getShownName() ?? 'A customer', $table),
            default => sprintf('%s served at %s', $this->describePlates($job), $table),
        };
    }

    /**
     * Describes the tables queued for cleaning: each with how far along it is, and how many minutes are left until it is
     * clean, counting the tables before it for the same employee
     * @param Collection<Employee> $employees The restaurant's employees
     * @param array<string, float> $boosts The cleaning skill helpers add to a cleaner, keyed by their uuid
     * @param array<string, Employee[]> $teams The helpers of each cleaner, keyed by the uuid of the cleaner
     * @return array The jobs, and the job each employee cleaning tables is on, keyed by their uuid
     */
    private function describeTableCleaning(Collection $employees, array $boosts, array $teams): array
    {
        $jobs = [];
        $tasks = [];

        foreach ($employees->filter(fn (Employee $employee) => $employee->worksAt(WorkStation::TABLE_CLEANING) && $employee->cleaning_skill > 0) as $cleaner) {
            $before = 0.0;
            $queue = $this->workQueueService->getTableQueue($cleaner, lock: false);
            foreach ($queue as $job) {
                $before += $job->getRemaining() / ($cleaner->cleaning_skill + ($boosts[$cleaner->uuid] ?? 0.0));
                $jobs[] = [
                    'uuid' => $job->uuid,
                    'table_uuid' => $job->table_uuid,
                    'employee_uuid' => $cleaner->uuid,
                    // The employees from the serving area who are helping to clean
                    'helper_uuids' => array_map(fn (Employee $helper) => $helper->uuid, $teams[$cleaner->uuid] ?? []),
                    'task' => $this->describeTask($job),
                    'progress' => $this->getProgress($job),
                    'minutes_left' => Minutes::display($before),
                ];
            }

            if ($queue->isNotEmpty()) {
                $tasks[$cleaner->uuid] = $this->describeTask($queue->first());
            }
        }

        return ['jobs' => $jobs, 'tasks' => $tasks];
    }

    /**
     * Describes the waiters' jobs: each with how far along it is, and how many minutes are left until it is done,
     * counting the jobs before it for the same waiter, or null when nobody waits its table
     * @param Restaurant $restaurant The restaurant
     * @param Collection<Employee> $employees The restaurant's employees, with their tables
     * @param Collection<Employee> $helpers The employees working in the serving area, whose trips are described as well
     * @param array<string, Employee[]> $teams The helpers of each table cleaner, keyed by the uuid of the cleaner
     * @return array The jobs, and the job each waiter or helper is on, keyed by their uuid
     */
    private function describeWaiting(Restaurant $restaurant, Collection $employees, Collection $helpers, array $teams): array
    {
        $jobs = [];
        $tasks = [];
        $waited = [];

        foreach ($this->workQueueService->getWaiters($employees) as $waiter) {
            $before = 0.0;
            $queue = $this->workQueueService->getWaitingQueue($waiter->Tables->pluck('uuid')->all(), lock: false);
            foreach ($queue as $job) {
                $before += $job->getRemaining();
                $jobs[] = $this->describeWaitingJob($job, Minutes::display($before));
                $waited[] = $job->uuid;
            }

            if ($queue->isNotEmpty()) {
                $tasks[$waiter->uuid] = $this->describeTask($queue->first());
            }
        }

        // A helper is on the trip they took over, or helps clean tables while they have none
        foreach ($helpers as $helper) {
            $before = 0.0;
            $queue = $this->workQueueService->getHelperQueue($helper, lock: false);
            foreach ($queue as $job) {
                $before += $job->getRemaining();
                $jobs[] = $this->describeWaitingJob($job, Minutes::display($before));
                $waited[] = $job->uuid;
            }

            if ($queue->isNotEmpty()) {
                $tasks[$helper->uuid] = $this->describeTask($queue->first());
            } else {
                $cleaner = $employees->first(fn (Employee $employee) => collect($teams[$employee->uuid] ?? [])->contains('uuid', $helper->uuid));
                if ($cleaner !== null) $tasks[$helper->uuid] = 'Helping ' . $cleaner->name . ' to clean tables';
            }
        }

        // Jobs of tables nobody waits wait as well
        $unwaited = Work::where('restaurant_uuid', $restaurant->uuid)->where('station', WorkStation::WAITING->value)
            ->whereNotIn('uuid', $waited)->with(['Table', 'ServedMeal.Recipe'])->orderBy('order')->get();
        foreach ($unwaited as $job) {
            $jobs[] = $this->describeWaitingJob($job, null);
        }

        return ['jobs' => $jobs, 'tasks' => $tasks];
    }

    /**
     * Describes a waiter's job, such as taking an order or bringing a plated portion
     * @param Work $job The job
     * @param int|null $minutesLeft How many minutes are left until it is done, or null when nobody waits its table
     * @return array The job
     */
    private function describeWaitingJob(Work $job, ?int $minutesLeft): array
    {
        return [
            'uuid' => $job->uuid,
            'table_uuid' => $job->table_uuid,
            'order_uuid' => $job->order_uuid,
            'billing' => $job->billing,
            'served_meal_uuid' => $job->served_meal_uuid,
            'employee_uuid' => $job->employee_uuid,
            'task' => $this->describeTask($job),
            'progress' => $this->getProgress($job),
            'minutes_left' => $minutesLeft,
        ];
    }

    /**
     * Describes what an employee is doing: the job of their work area, the job they are on as a waiter, the tables
     * they wait, or nothing
     * @param Employee $employee The employee
     * @param array<string, string> $tasks The job of each work area, keyed by its code
     * @param array<string, string> $employeeTasks The job of employees working on their own, such as cleaners and
     *                                             waiters, keyed by their uuid
     * @return string What they are doing
     */
    private function describeEmployeeTask(Employee $employee, array $tasks, array $employeeTasks): string
    {
        if (isset($employeeTasks[$employee->uuid])) {
            return $employeeTasks[$employee->uuid];
        }

        // The cooking area has no queue, as the cookers do the cooking while the cooks look after them
        $cooking = null;
        if ($employee->worksAt(WorkStation::COOKING)) {
            $cooking = Meal::where('restaurant_uuid', $employee->restaurant_uuid)->where('status', Meal::STATUS_COOKING)->exists()
                ? 'Cooking' : 'Cooking (idle)';
        }

        // Someone in both areas does their prepping at half speed, besides looking after the cookers
        if ($employee->worksAt(WorkStation::PREP)) {
            return $cooking !== null ? sprintf('%s, and %s', $tasks[WorkStation::PREP->value], strtolower($cooking)) : $tasks[WorkStation::PREP->value];
        }

        if ($cooking !== null) {
            return $cooking;
        }

        if ($employee->station !== null) {
            return $tasks[$employee->station->value];
        }

        if ($employee->Tables->isNotEmpty()) {
            return sprintf('Waiting %d/%d', $employee->Tables->count(), $employee->waiting_capacity);
        }

        return 'Idle';
    }

    /**
     * Describes a job, such as "Prepping Stew", "Cleaning 3 Plate", "Cleaning Booth", "Taking an order at Booth", "Taking the bill at Booth", "Seating Bilbo at Booth"
     * or "Bringing Stew to Booth"
     * @param Work $job The job
     * @return string The description
     */
    private function describeTask(Work $job): string
    {
        return match ($job->station) {
            WorkStation::PREP => $job->output_uuid !== null
                ? sprintf('Converting %s %s', $job->input_amount + 0, $job->Input?->name ?? 'ingredients')
                : 'Prepping ' . ($job->Meal?->Recipe?->name ?? 'a meal'),
            WorkStation::CLEANING => sprintf('Cleaning %d %s', $job->amount, $job->Equipment?->name ?? 'equipment'),
            WorkStation::TABLE_CLEANING => 'Cleaning ' . ($job->Table?->name ?? 'a table'),
            WorkStation::WAITING => match (true) {
                $job->clearing => sprintf('Clearing %s from %s', $this->describePlates($job), $job->Table?->name ?? 'a table'),
                $job->billing => 'Taking the bill at ' . ($job->Table?->name ?? 'a table'),
                $job->order_uuid !== null => 'Taking an order at ' . ($job->Table?->name ?? 'a table'),
                $job->customer_uuid !== null => sprintf('Seating %s at %s', $job->Customer?->getShownName() ?? 'a customer', $job->Table?->name ?? 'a table'),
                default => sprintf('Bringing %s to %s', $this->describePlates($job), $job->Table?->name ?? 'a table'),
            },
        };
    }

    /**
     * Names the plates a waiter's trip brings, such as "Stew" or "Stew, Soup" when more are carried along
     * @param Work $job The job of the trip
     * @return string The names of the plates
     */
    private function describePlates(Work $job): string
    {
        $names = collect([$job])->merge($job->Carried)->map(fn (Work $trip) => $trip->ServedMeal?->Recipe?->name)->filter();

        return $names->isNotEmpty() ? $names->join(', ') : 'a plate';
    }

    /**
     * Gets how far along a job is, from 0 to 1. A plate carried along is as far as the trip it is on
     * @param Work $job The job
     * @return int|float The progress
     */
    private function getProgress(Work $job): int|float
    {
        $job = $job->Carrier ?? $job;

        return $job->work > 0 ? round($job->progress / $job->work, 4) : 0;
    }
}
