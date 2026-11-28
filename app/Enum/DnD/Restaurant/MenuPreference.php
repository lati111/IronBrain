<?php

namespace App\Enum\DnD\Restaurant;

/** Whether a guest orders from the menu only */
class MenuPreference
{
    /** Only orders what is on the menu */
    public const string ON_MENU = 'on_menu';
    /** Also orders what is off the menu */
    public const string IGNORES = 'ignores';

    /**
     * Gets every preference
     * @return string[] The preferences
     */
    public static function all(): array
    {
        return [self::ON_MENU, self::IGNORES];
    }
}
