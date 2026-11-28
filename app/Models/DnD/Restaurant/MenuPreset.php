<?php

namespace App\Models\DnD\Restaurant;

use App\Models\DnD\Restaurant\Interfaces\RestaurantDataModel;

/**
 * A saved menu, which can be loaded to put exactly its recipes on the menu
 * @inheritdoc
 * @property string name The name of the preset
 * @property string[] recipes The uuids of the recipes that are on the menu
 */
class MenuPreset extends RestaurantDataModel
{
    /** @inheritdoc */
    public const string TABLE_NAME = 'dnd__restaurant_menu_preset';
    /** @inheritdoc */
    protected $table = self::TABLE_NAME;

    /** @inheritdoc */
    protected $casts = [
        'recipes' => 'array',
    ];
}
