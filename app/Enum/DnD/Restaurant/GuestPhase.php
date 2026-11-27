<?php

namespace App\Enum\DnD\Restaurant;

/** The phases of a service day that guests and groups on the guestlist are expected in */
class GuestPhase
{
    public const string OPENING = 'opening';
    public const string MORNING = 'morning';
    public const string LUNCH_RUSH = 'lunch_rush';
    public const string AFTERNOON = 'afternoon';

    /**
     * Gets every phase, in the order they happen during the day
     * @return string[] The phases
     */
    public static function all(): array
    {
        return [self::OPENING, self::MORNING, self::LUNCH_RUSH, self::AFTERNOON];
    }
}
