<?php

namespace App\Models\DnD\Restaurant;

use App\Enum\DnD\Restaurant\CookerType;
use App\Models\DnD\Restaurant\Interfaces\RestaurantDataModel;

/**
 * @inheritdoc
 * @property string name The display name of the cooker
 * @property string|null description The description of the cooker
 * @property CookerType type The type of cooker, which decides the recipes it can cook
 * @property float multiplier The multiplier this cooker applies
 * @property integer quality_bonus What meals made with this cooker gain in quality, flat
 * @property float quality_multiplier The share of the quality a meal has when it reaches this cooker that it gains as
 *                                    true quality. It adds up with the equipment used with it, so 0.1 and 0.2 add 30%
 * @property integer amount How many of the cooker the restaurant has, each of which cooks one meal at a time
 */
class Cooker extends RestaurantDataModel
{
    /** @inheritdoc */
    public const string TABLE_NAME = 'dnd__restaurant_cooker';
    /** @inheritdoc */
    protected $table = self::TABLE_NAME;

    /** @inheritdoc */
    protected $casts = [
        'type'               => CookerType::class,
        'multiplier'         => 'float',
        'quality_bonus'      => 'integer',
        'quality_multiplier' => 'float',
        'amount'             => 'integer',
    ];
}
