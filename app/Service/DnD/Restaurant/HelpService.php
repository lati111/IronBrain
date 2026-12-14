<?php

namespace App\Service\DnD\Restaurant;

use App\Enum\DnD\Restaurant\WorkStation;
use App\Models\DnD\Restaurant\Employee;
use App\Models\DnD\Restaurant\Work;
use Illuminate\Database\Eloquent\Collection;

/**
 * The employees working in the serving area, who help the others in order of priority: they bring the plates a waiter
 * has no room for on their trip, then take away the eaten plates the waiter has no room for, and clean tables with
 * those cleaners have left. A helper only does one at a time
 */
class HelpService
{
    /** @var float How much of their own cleaning skill a helper adds to the cleaner they help */
    public const float CLEANING_SHARE = 0.5;

    public function __construct(
        private readonly WorkQueueService $workQueueService,
    ) {
    }

    /**
     * Gets the employees working in the serving area who can carry plates
     * @param Collection<Employee> $employees The restaurant's employees
     * @return Collection<Employee> The helpers
     */
    public function getHelpers(Collection $employees): Collection
    {
        return $employees->filter(fn (Employee $employee) => $employee->worksAt(WorkStation::SERVING))->values();
    }

    /**
     * Has the helpers without a trip take over the plates queued behind the trip of a waiter who is at capacity. The
     * serving of plates goes before taking them away
     * @param Collection<Employee> $helpers The helpers
     * @param Collection<Employee> $waiters The waiters, with their tables
     */
    public function assignTrips(Collection $helpers, Collection $waiters): void
    {
        foreach ($helpers as $helper) {
            if ($this->workQueueService->getHelperQueue($helper, lock: false)->isNotEmpty() || $helper->capacity <= 0) continue;

            foreach ([false, true] as $clearing) {
                foreach ($waiters as $waiter) {
                    if ($this->takeTrip($helper, $waiter, $clearing)) continue 3;
                }
            }
        }
    }

    /**
     * Gets how much faster each table cleaner cleans with the help of the helpers who have no trip
     * @param Collection<Employee> $helpers The helpers
     * @param Collection<Employee> $cleaners The employees cleaning tables
     * @return array<string, float> The cleaning skill added to each cleaner, keyed by their uuid
     */
    public function getCleaningBoosts(Collection $helpers, Collection $cleaners): array
    {
        return array_map(
            fn (array $team) => array_sum(array_map(fn (Employee $helper) => $helper->cleaning_skill * self::CLEANING_SHARE, $team)),
            $this->getCleaningHelpers($helpers, $cleaners),
        );
    }

    /**
     * Gets who helps each table cleaner. Every helper helps the cleaner who has the most left to clean, once the help
     * already given is counted
     * @param Collection<Employee> $helpers The helpers
     * @param Collection<Employee> $cleaners The employees cleaning tables
     * @return array<string, Employee[]> The helpers of each cleaner, keyed by the uuid of the cleaner
     */
    public function getCleaningHelpers(Collection $helpers, Collection $cleaners): array
    {
        $left = [];
        foreach ($cleaners->where('cleaning_skill', '>', 0) as $cleaner) {
            $work = $this->workQueueService->getTableQueue($cleaner, lock: false)->sum(fn (Work $job) => $job->getRemaining());
            if ($work > 0) $left[$cleaner->uuid] = [$work, $cleaner->cleaning_skill];
        }

        $teams = [];
        foreach ($helpers->where('cleaning_skill', '>', 0)->sortByDesc('cleaning_skill') as $helper) {
            if ($left === [] || $this->workQueueService->getHelperQueue($helper, lock: false)->isNotEmpty()) continue;

            // The one that takes the longest still, which is how long its work lasts at the speed it has now
            uasort($left, fn (array $a, array $b) => $b[0] / $b[1] <=> $a[0] / $a[1]);
            $uuid = array_key_first($left);
            $teams[$uuid][] = $helper;
            $left[$uuid][1] += $helper->cleaning_skill * self::CLEANING_SHARE;
        }

        return $teams;
    }

    /**
     * Has a helper take over the plates queued for the table a waiter is on a full trip to, up to what the helper
     * carries. The trip they make takes as long as the waiter's, and the rest of the queue stays with the waiter
     * @param Employee $helper The helper
     * @param Employee $waiter The waiter, with their tables
     * @param bool $clearing Whether to take away eaten plates, instead of bringing plates
     * @return bool Whether they took over a trip
     */
    private function takeTrip(Employee $helper, Employee $waiter, bool $clearing): bool
    {
        $queue = $this->workQueueService->getWaitingQueue($waiter->Tables->pluck('uuid')->all());
        $current = $queue->first();
        if ($current === null || $current->served_meal_uuid === null || $current->clearing !== $clearing) return false;

        // Taking away takes more plates at a time than bringing
        $factor = $clearing ? WorkQueueService::CLEARING_CAPACITY_FACTOR : 1;
        if ($current->Carried->count() + 1 < $waiter->capacity * $factor) return false;

        $queued = $queue->filter(fn (Work $job) => $job->table_uuid === $current->table_uuid && $job->served_meal_uuid !== null
            && $job->clearing === $clearing && $job->uuid !== $current->uuid && $job->carrier_uuid !== $current->uuid)->values();
        if ($queued->isEmpty()) return false;

        $taken = $queued->take($helper->capacity * $factor)->values();
        $minutes = ($taken->first()->Carrier ?? $taken->first())->work;

        // The plates left behind on a trip whose first plate was taken go on a trip of their own
        foreach ($queued->diff($taken)->groupBy(fn (Work $job) => $job->carrier_uuid ?? $job->uuid) as $leaderUuid => $left) {
            $leader = $queue->firstWhere('uuid', $leaderUuid);
            if ($leader === null || !$taken->contains('uuid', $leaderUuid)) continue;

            $first = $left->first();
            $first->carrier_uuid = null;
            $first->work = $leader->work;
            $first->save();
            foreach ($left->skip(1) as $job) {
                $job->carrier_uuid = $first->uuid;
                $job->save();
            }
        }

        $lead = $taken->first();
        foreach ($taken as $job) {
            $job->employee_uuid = $helper->uuid;
            $job->carrier_uuid = $job->is($lead) ? null : $lead->uuid;
            $job->work = $job->is($lead) ? $minutes : 0;
            $job->progress = 0;
            $job->order = $lead->order;
            $job->save();
        }

        return true;
    }
}
