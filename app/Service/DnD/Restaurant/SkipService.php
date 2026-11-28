<?php

namespace App\Service\DnD\Restaurant;

use App\Models\DnD\Restaurant\Meal;
use App\Models\DnD\Restaurant\Restaurant;
use Carbon\Carbon;

/**
 * Lists what is about to happen during service, besides cleaning, so the clock can be moved forward to the moment it does
 */
class SkipService
{
    /** The most events that are listed */
    public const int MAX_EVENTS = 12;

    public function __construct(
        private readonly WorkStateService $workStateService,
        private readonly GuestlistService $guestlistService,
        private readonly VisitService $visitService,
        private readonly ConsumptionService $consumptionService,
    ) {
    }

    /**
     * Lists the events ahead, closest first: work that finishes, including orders taken and plates served and taken
     * away, meals that finish cooking, guests that arrive, customers that finish eating, order again or leave
     * @param Restaurant $restaurant The restaurant
     * @return array The events, each with a label, the time it happens at as H:i and the minutes until then
     */
    public function getEvents(Restaurant $restaurant): array
    {
        $now = $restaurant->getNow();
        $events = [
            ...$this->workStateService->getEvents($restaurant),
            ...$this->getCooking($restaurant, $now),
            ...$this->guestlistService->getArrivals($restaurant),
            ...$this->consumptionService->getEvents($restaurant),
            ...$this->visitService->getEvents($restaurant),
        ];

        usort($events, fn (array $a, array $b) => $a['at'] <=> $b['at']);

        return collect($events)->take(self::MAX_EVENTS)->map(fn (array $event) => [
            'label' => $event['label'],
            'at' => $event['at']->format('H:i'),
            // Rounded up, as the event has not happened until the whole minute has passed
            'minutes' => max(1, (int) ceil(($event['at']->getTimestamp() - $now->getTimestamp()) / 60)),
        ])->values()->all();
    }

    /**
     * Lists the meals that finish cooking
     * @param Restaurant $restaurant The restaurant
     * @param Carbon $now The restaurant's current time
     * @return array The events, each with a label and the moment it happens at
     */
    private function getCooking(Restaurant $restaurant, Carbon $now): array
    {
        return Meal::where('restaurant_uuid', $restaurant->uuid)->where('status', Meal::STATUS_COOKING)
            ->where('cooking_ends_at', '>', $now)->with('Recipe')->get()
            ->map(fn (Meal $meal) => ['label' => $meal->Recipe->name . ' finishes cooking', 'at' => $meal->cooking_ends_at])
            ->all();
    }
}
