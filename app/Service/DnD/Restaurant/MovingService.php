<?php

namespace App\Service\DnD\Restaurant;

use App\Enum\DnD\Restaurant\WorkStation;
use App\Models\DnD\Restaurant\Employee;
use App\Models\DnD\Restaurant\Meal;
use App\Models\DnD\Restaurant\Restaurant;
use App\Models\DnD\Restaurant\Work;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Moving meals between prep, the cookers and the serving area, which takes the cooks a minute, however many meals they carry at once. The meal
 * is in its new place at once, and its cooking or cooling off only starts when it has been moved. Without a cook
 * nobody is there to carry it, so it is moved at once
 */
class MovingService
{
    /** @var float How many minutes moving a meal takes */
    public const float MOVE_MINUTES = 1.0;

    //| Queue

    /**
     * Queues the moving of a meal that was just put in a cooker or taken out of one, replacing a move still going on
     * @param Restaurant $restaurant The restaurant
     * @param Meal $meal The meal, in the place it is moved to
     * @return bool Whether the move is queued, which it isn't when there is no cook to do it
     */
    public function queue(Restaurant $restaurant, Meal $meal): bool
    {
        Work::where('meal_uuid', $meal->uuid)->where('station', WorkStation::MOVING->value)->delete();
        if ($this->getCooks($restaurant)->isEmpty()) {
            return false;
        }

        $job = new Work();
        $job->restaurant_uuid = $restaurant->uuid;
        $job->station = WorkStation::MOVING;
        $job->meal_uuid = $meal->uuid;
        $job->amount = 1;
        $job->work = self::MOVE_MINUTES;
        $job->progress = 0;
        $job->order = (int) Work::where('restaurant_uuid', $restaurant->uuid)->where('station', WorkStation::MOVING->value)->max('order') + 1;
        $job->save();

        return true;
    }

    /**
     * Gets the cooks, who do the moving
     * @param Restaurant $restaurant The restaurant
     * @return Collection<Employee> The employees working in the cooking area
     */
    private function getCooks(Restaurant $restaurant): Collection
    {
        return Employee::where('restaurant_uuid', $restaurant->uuid)->orderBy('name')->get()
            ->filter(fn (Employee $employee) => $employee->worksAt(WorkStation::COOKING))->values();
    }

    //| Moving

    /**
     * Works out which moves the cooks finish over a stretch of time, and how far they get with the others. The cooks
     * carry everything that is waiting at once, so every move takes its own minute however many there are
     * @param Restaurant $restaurant The restaurant
     * @param float $minutes How many minutes pass
     * @param Carbon $start When the stretch of time starts, in the restaurant's time
     * @return array<int, array{0: Carbon, 1: Work}> When each move that gets done is done, in order
     */
    public function plan(Restaurant $restaurant, float $minutes, Carbon $start): array
    {
        if ($this->getCooks($restaurant)->isEmpty()) {
            return [];
        }

        $finished = [];
        $jobs = Work::where('restaurant_uuid', $restaurant->uuid)->where('station', WorkStation::MOVING->value)
            ->orderBy('order')->orderBy('created_at')->get();

        foreach ($jobs as $job) {
            $left = $job->getRemaining();
            if ($left > $minutes) {
                $job->progress = round($job->progress + $minutes, 2);
                $job->save();
                continue;
            }

            $finished[] = [$start->copy()->addSeconds((int) round($left * 60)), $job];
        }

        usort($finished, fn (array $first, array $second) => $first[0] <=> $second[0]);

        return $finished;
    }

    /**
     * Finishes a move, which sets a meal in a cooker cooking and starts a meal taken out of one cooling off
     * @param BoostService $boostService The boost service, which works out when the meal is done
     * @param Work $job The job
     * @param Carbon $at When the move was done, in the restaurant's time
     */
    public function finish(BoostService $boostService, Work $job, Carbon $at): void
    {
        $meal = $job->Meal;
        $job->delete();
        if ($meal === null) {
            return;
        }

        if ($meal->status === Meal::STATUS_COOKING) {
            $boostService->reschedule($meal, $at);
            return;
        }

        $meal->cooled_at ??= $at;
        $meal->save();
    }
}
