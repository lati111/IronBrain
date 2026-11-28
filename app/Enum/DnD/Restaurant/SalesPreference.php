<?php

namespace App\Enum\DnD\Restaurant;

/** How much a guest goes for meals that are on sale when they pick one */
class SalesPreference
{
    /** Picks without looking at the sales */
    public const string IGNORES = 'ignores';
    /** Has a small flat chance to pick from what is on sale */
    public const string MILDLY = 'mildly';
    /** Has a chance to pick from what is on sale that grows with the sale percentage */
    public const string PREFERS = 'prefers';
    /** Always picks from what is on sale */
    public const string GREATLY = 'greatly';

    /**
     * Gets every preference
     * @return string[] The preferences
     */
    public static function all(): array
    {
        return [self::IGNORES, self::MILDLY, self::PREFERS, self::GREATLY];
    }
}
