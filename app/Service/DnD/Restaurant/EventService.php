<?php

namespace App\Service\DnD\Restaurant;

use App\Models\DnD\Restaurant\Customer;
use App\Models\DnD\Restaurant\Event;
use App\Models\DnD\Restaurant\Restaurant;
use Carbon\Carbon;

/** Keeps the event log of a restaurant, which lists what happened during its services */
class EventService
{
    /** @var int How many of the latest events are listed */
    public const int MAX_EVENTS = 100;

    /** Stands for the name of the customer an event is about in its label, as who sees what name depends on the viewer */
    public const string CUSTOMER_TAG = '{customer}';

    /**
     * Adds an event to the log
     * @param Restaurant $restaurant The restaurant
     * @param string $label What happened
     * @param string|null $subjectType What the event opens, one of the Event::SUBJECT constants
     * @param string|null $subjectUuid The uuid of what the event opens
     * @param Carbon|null $at When it happened in the restaurant's time, or the restaurant's current time
     */
    public function log(Restaurant $restaurant, string $label, ?string $subjectType = null, ?string $subjectUuid = null, ?Carbon $at = null): void
    {
        $event = new Event();
        $event->restaurant_uuid = $restaurant->uuid;
        $event->label = $label;
        $event->subject_type = $subjectType;
        $event->subject_uuid = $subjectUuid;
        $event->happened_at = $at ?? $restaurant->getNow();
        $event->save();
    }

    /**
     * Takes the events off the notifications, as the owner moved the clock on
     * @param Restaurant $restaurant The restaurant
     */
    public function clear(Restaurant $restaurant): void
    {
        Event::where('restaurant_uuid', $restaurant->uuid)->where('cleared', false)->update(['cleared' => true]);
    }

    /**
     * Lists the latest events, newest first. A customer is named as the one looking sees them, so players don't learn
     * a name that wasn't revealed to them
     * @param Restaurant $restaurant The restaurant
     * @return array The events, with the time they happened at as H:i
     */
    public function describe(Restaurant $restaurant): array
    {
        $events = Event::where('restaurant_uuid', $restaurant->uuid)->orderByDesc('happened_at')->orderByDesc('created_at')
            ->limit(self::MAX_EVENTS)->get();
        $customers = Customer::whereIn('uuid', $events->where('subject_type', Event::SUBJECT_CUSTOMER)->pluck('subject_uuid'))->get()->keyBy('uuid');

        return $events
            ->map(fn (Event $event) => [
                'uuid' => $event->uuid,
                'label' => str_replace(self::CUSTOMER_TAG, $customers->get($event->subject_uuid)?->getShownName() ?? 'A customer', $event->label),
                'subject_type' => $event->subject_type,
                'subject_uuid' => $event->subject_uuid,
                'time' => $event->happened_at->format('H:i'),
                'cleared' => $event->cleared,
            ])->all();
    }
}
