<?php

namespace App\Models\DnD\Compendium;

use App\Models\DnD\Compendium\Interfaces\DndCompendiumModel;

/**
 * A resource pool for a character
 * @inheritdoc
 * @property string code The internal code used to identify the resource pool
 * @property string name The display name for this resource
 * @property int recharge_interval When the resource recharges, as one of the intervals below
 * @property string|null recharge_formula The formula used to calculate how much is recharged. When null recharges all
 */
class Resource extends DndCompendiumModel
{
    /** @inheritdoc */
    public const string TABLE_NAME = 'dnd__compendium_resource';
    /** @inheritdoc */
    protected $table = self::TABLE_NAME;

    /** @inheritdoc */
    protected $fillable = [
        'code',
    ];

    /** @inheritdoc */
    protected $casts = [
        'recharge_interval' => 'integer',
    ];

    //| Recharge intervals

    public const int RECHARGE_NEVER = 0;
    public const int RECHARGE_SHORT_REST = 1;
    public const int RECHARGE_LONG_REST = 2;
    public const int RECHARGE_DAWN = 3;
}
