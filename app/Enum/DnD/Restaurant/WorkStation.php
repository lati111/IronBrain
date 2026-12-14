<?php

namespace App\Enum\DnD\Restaurant;

/**
 * Where employees work and work is queued. The prep and cleaning areas of the kitchen each have a queue worked through
 * by the employees there, while waiting has a queue for every table, worked through by its waiter. The cooking area
 * has no queue, as meals cook in the cookers, but only while someone works there. Cleaning the tables of the floor has
 * a queue for every employee working there, while serving has none, as those there take over the work of the waiters and
 * table cleaners. The case values are the internal codes stored in the database, while the
 * labels are what is displayed to the user
 */
enum WorkStation: string
{
    /** Prepping planned meals, at the employees' prep speed */
    case PREP           = 'prep';
    /** Cleaning dirty equipment, at the employees' cleaning skill */
    case CLEANING       = 'cleaning';
    /** Cleaning the tables of the floor, which only those working here do and nothing else, at their cleaning skill */
    case TABLE_CLEANING = 'table_cleaning';
    /** Looking after the cookers, which only cook while someone does */
    case COOKING        = 'cooking';
    /** Taking orders and bringing plated portions, by the waiter of the table, at normal speed */
    case WAITING        = 'waiting';
    /** Plating the portions of cooked meals, by those working in the serving area first and those at prep otherwise */
    case PLATING        = 'plating';
    /** Moving a meal from the prep area to the cooking area and on to the serving area, by the cooks */
    case MOVING         = 'moving';
    /** Helping the waiters and table cleaners when they have more to do than they carry or clean at once */
    case SERVING        = 'serving';

    /**
     * Gets the display name of the work area
     * @return string The display name
     */
    public function label(): string
    {
        return match ($this) {
            self::PREP           => 'Prep',
            self::CLEANING       => 'Dishwashing',
            self::TABLE_CLEANING => 'Cleaning',
            self::COOKING        => 'Cooking',
            self::WAITING        => 'Waiting',
            self::PLATING        => 'Plating',
            self::MOVING         => 'Moving',
            self::SERVING        => 'Serving',
        };
    }

    /**
     * Gets the work areas of the kitchen with a queue of work, which the employees there work through
     * @return self[] The work areas
     */
    public static function areas(): array
    {
        return [self::PREP, self::CLEANING];
    }

    /**
     * Gets the work areas of the kitchen employees can be put to work in
     * @return self[] The work areas
     */
    public static function assignable(): array
    {
        return [self::PREP, self::COOKING, self::CLEANING, self::TABLE_CLEANING, self::SERVING];
    }

    /**
     * Gets the internal codes of the work areas of the kitchen, which employees can be put to work in
     * @return string[] The internal codes
     */
    public static function values(): array
    {
        return array_map(fn (self $station) => $station->value, self::assignable());
    }
}
