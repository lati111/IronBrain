<?php

namespace App\Enum\DnD\Restaurant;

/** How much a guest goes for meals that are already cooking or cooked when they pick one */
class KitchenPreference
{
    /** Picks whatever fits, in the kitchen or not */
    public const string IGNORES = 'ignores';
    /** Has a chance to pick from what is in the kitchen, and expects to wait longer for anything else */
    public const string PREFERS = 'prefers';
    /** Only picks what is in the kitchen */
    public const string ALWAYS = 'always';

    /**
     * Gets every preference
     * @return string[] The preferences
     */
    public static function all(): array
    {
        return [self::IGNORES, self::PREFERS, self::ALWAYS];
    }
}
