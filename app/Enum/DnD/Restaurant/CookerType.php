<?php

namespace App\Enum\DnD\Restaurant;

/**
 * The types of cooker. The case values are the internal codes stored in the database, while the labels are what is
 * displayed to the user
 */
enum CookerType: string
{
    case STOVE   = 'stove';
    case OVEN    = 'oven';
    case GRILL   = 'grill';
    case FREEZER = 'freezer';

    /**
     * Gets the display name of the type
     * @return string The display name
     */
    public function label(): string
    {
        return match ($this) {
            self::STOVE   => 'Stove',
            self::OVEN    => 'Oven',
            self::GRILL   => 'Grill',
            self::FREEZER => 'Freezer',
        };
    }

    /**
     * Gets the internal codes of every type
     * @return string[] The internal codes
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
