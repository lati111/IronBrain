<?php

namespace App\Enum\DnD\Restaurant;

/** The meals a guest can have an auto-order for, each with options of its own */
class OrderMeal
{
    public const string MAIN = 'main';
    public const string LUNCH = 'lunch';
    public const string EXTENDED = 'extended';

    /**
     * Gets every meal, in the order they are shown
     * @return string[] The meals
     */
    public static function all(): array
    {
        return [self::MAIN, self::LUNCH, self::EXTENDED];
    }
}
