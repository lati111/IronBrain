<?php

namespace App\Service\DnD\Restaurant;

use App\Enum\DnD\Restaurant\WorkStation;
use App\Models\DnD\Restaurant\Employee;
use App\Models\DnD\Restaurant\Restaurant;
use App\Models\DnD\Restaurant\ServedMeal;
use App\Models\DnD\Restaurant\Work;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;

/**
 * Plating the portions of cooked meals, a minute at a time. Those working in the serving area plate first, and those at
 * prep plate when nobody there can, at half speed and with half their plating skill. Every plater works through the
 * queue on their own, taking the oldest portion, and keeps taking portions of the recipe they are on while they hold
 * its serving tools. The tools are put away dirty once the last portion of that recipe is plated, or when the plater
 * switches to another recipe. A portion that is done gets the plating skill of its plater as quality, unless the
 * restaurant plates in swift mode, where the plating skill makes them plate faster instead
 */
class PlatingService
{
    public function __construct(private readonly EquipmentService $equipmentService)
    {
    }

    //| Queue

    /**
     * Queues a plated portion to be plated, which takes as long as the plating speed of its recipe
     * @param Restaurant $restaurant The restaurant
     * @param ServedMeal $plate The portion, which is plated once the job is done
     * @param float $minutes How long plating it takes at normal speed
     */
    public function queue(Restaurant $restaurant, ServedMeal $plate, float $minutes): void
    {
        $job = new Work();
        $job->restaurant_uuid = $restaurant->uuid;
        $job->station = WorkStation::PLATING;
        $job->served_meal_uuid = $plate->uuid;
        $job->amount = 1;
        $job->work = $minutes;
        $job->progress = 0;
        $job->order = (int) Work::where('restaurant_uuid', $restaurant->uuid)->where('station', WorkStation::PLATING->value)->max('order') + 1;
        $job->save();
    }

    /**
     * Checks whether any portion is waiting to be plated
     * @param Restaurant $restaurant The restaurant
     * @return bool Whether there is
     */
    public function hasQueue(Restaurant $restaurant): bool
    {
        return Work::where('restaurant_uuid', $restaurant->uuid)->where('station', WorkStation::PLATING->value)->exists();
    }

    //| Plating

    /**
     * Gets the employees who plate, those in the serving area first and then those at prep
     * @param Collection<Employee> $employees The restaurant's employees
     * @return Collection<Employee> The platers
     */
    public function getPlaters(Collection $employees): Collection
    {
        $serving = $employees->filter(fn (Employee $employee) => $employee->worksAt(WorkStation::SERVING))->sortBy('name');
        $prepping = $employees->filter(fn (Employee $employee) => $employee->worksAt(WorkStation::PREP) && !$employee->worksAt(WorkStation::SERVING))->sortBy('name');

        return $serving->merge($prepping)->values();
    }

    /**
     * Gets how much of their plating skill counts for an employee
     * @param Employee $employee The employee
     * @return float The skill that counts
     */
    public function getSkill(Employee $employee): float
    {
        return $employee->plating_skill * ($employee->worksAt(WorkStation::SERVING) ? 1 : Employee::PLATING_WHILE_PREPPING);
    }

    /**
     * Gets how many minutes of plating an employee gets done in a minute
     * @param Employee $employee The employee
     * @param bool $swift Whether the restaurant plates in swift mode
     * @return float The pace, where 1 is normal
     */
    public function getPace(Employee $employee, bool $swift): float
    {
        return $employee->getSpeed(WorkStation::PLATING) * ($swift ? $this->getSkill($employee) : 1);
    }

    /**
     * Has the platers work on the queue for a stretch of time. Work on a portion carries over to the next stretch, and
     * the portions that get done are finished at the end of it
     * @param Restaurant $restaurant The restaurant
     * @param Collection<Employee> $employees The restaurant's employees
     * @param float $minutes How many minutes pass
     * @param Carbon $at When the stretch of time starts, in the restaurant's time
     * @return string[] The uuids of the employees who plated, who have no time left to help
     */
    public function advance(Restaurant $restaurant, Collection $employees, float $minutes, Carbon $at): array
    {
        $busy = [];
        $end = $at->copy()->addSeconds((int) round($minutes * 60));
        $swift = (bool) $restaurant->swift_plating;

        foreach ($this->getPlaters($employees) as $plater) {
            $budget = round($minutes * $this->getPace($plater, $swift), 4);

            while ($budget > 0 && ($job = $this->takeJob($restaurant, $plater)) !== null) {
                $busy[] = $plater->uuid;
                $work = min($budget, $job->getRemaining());
                $budget = round($budget - $work, 4);
                $job->progress = round($job->progress + $work, 2);
                $job->isFinished() ? $this->finish($job, $plater, $end, $swift) : $job->save();
            }

            $this->putAwayTools($restaurant, $plater);
        }

        return $busy;
    }

    /**
     * Finishes a portion, which gets the skill of the one who plated it as quality
     * @param Work $job The job
     * @param Employee $plater The employee who plated it
     * @param Carbon $at When it was done, in the restaurant's time
     * @param bool $swift Whether the restaurant plates in swift mode
     */
    private function finish(Work $job, Employee $plater, Carbon $at, bool $swift): void
    {
        $plate = $job->ServedMeal;
        if ($plate !== null) {
            $bonus = $swift ? 0.0 : round($this->getSkill($plater), 2);
            if ($plate->quality !== null && $bonus > 0) {
                $plate->quality = round($plate->quality + $bonus, 2);
                $plate->quality_stages = ($plate->quality_stages ?? []) + ['plating' => $bonus];
            }
            $plate->plated_at = $at;
            $plate->save();
        }

        $job->delete();
    }

    //| Serving tools

    /**
     * Gets the next portion a plater works on: one of the recipe they hold the tools for, or else the first one they can
     * get the tools for. Those tools are put in use, and the tools of the recipe they came from are put away dirty
     * @param Restaurant $restaurant The restaurant
     * @param Employee $plater The employee
     * @return Work|null The job, or null when nothing is left they can plate
     */
    private function takeJob(Restaurant $restaurant, Employee $plater): ?Work
    {
        $queue = Work::where('restaurant_uuid', $restaurant->uuid)
            ->where('station', WorkStation::PLATING->value)
            ->whereColumn('progress', '<', 'work')
            ->with('ServedMeal')
            ->orderBy('order')->orderBy('created_at')
            ->lockForUpdate()->get();

        $held = $plater->plating_hold['recipe_uuid'] ?? null;
        $job = $held !== null ? $queue->first(fn (Work $job) => $job->ServedMeal?->recipe_uuid === $held) : null;
        if ($job !== null) {
            return $job;
        }

        foreach ($queue as $job) {
            if ($job->ServedMeal === null) {
                continue;
            }

            $tools = $job->ServedMeal->tools ?? [];
            try {
                $this->equipmentService->useTools($restaurant, $tools);
            } catch (InvalidArgumentException) {
                continue;
            }

            $this->putAwayTools($restaurant, $plater, force: true);
            $plater->plating_hold = ['recipe_uuid' => $job->ServedMeal->recipe_uuid, 'equipment' => $tools];
            $plater->save();

            return $job;
        }

        return null;
    }

    /**
     * Has a plater put the serving tools they hold away dirty, once no portion of their recipe is left to plate
     * @param Restaurant $restaurant The restaurant
     * @param Employee $plater The employee
     * @param bool $force Whether to put them away even when portions of the recipe are left, as when switching recipes
     */
    private function putAwayTools(Restaurant $restaurant, Employee $plater, bool $force = false): void
    {
        $held = $plater->plating_hold;
        if ($held === null) {
            return;
        }

        $left = !$force && Work::where('restaurant_uuid', $restaurant->uuid)->where('station', WorkStation::PLATING->value)
            ->whereColumn('progress', '<', 'work')
            ->whereHas('ServedMeal', fn ($query) => $query->where('recipe_uuid', $held['recipe_uuid']))->exists();
        if ($left) {
            return;
        }

        $this->equipmentService->releaseEquipment($restaurant, $held['equipment'], dirty: true);
        $plater->plating_hold = null;
        $plater->save();
    }
}
