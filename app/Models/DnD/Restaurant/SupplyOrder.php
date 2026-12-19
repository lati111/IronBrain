<?php

namespace App\Models\DnD\Restaurant;

use App\Models\DnD\Restaurant\Interfaces\RestaurantDataModel;
use Carbon\Carbon;

/**
 * An order of ingredients that is paid for and delivered to the pile on the same date every month
 * @inheritdoc
 * @property string name What the order is shown as
 * @property integer day The day of the month it is delivered on. Months that are shorter get it on their last day
 * @property integer cost What the order costs each time, in bits
 * @property array $items What is delivered, as ingredient_uuid and amount
 * @property Carbon last_delivered_on The restaurant's date it was last delivered on, or when it was set up
 */
class SupplyOrder extends RestaurantDataModel
{
    /** @inheritdoc */
    public const string TABLE_NAME = 'dnd__restaurant_supply_order';
    /** @inheritdoc */
    protected $table = self::TABLE_NAME;

    /** @inheritdoc */
    protected $casts = [
        'day' => 'integer',
        'cost' => 'integer',
        'items' => 'array',
        'last_delivered_on' => 'date:Y-m-d',
    ];

    /**
     * Gets the date the order was last due on, counting today
     * @param Carbon $today The restaurant's current date
     * @return Carbon The most recent date, up to today, that falls on the order's day
     */
    public function getLastDue(Carbon $today): Carbon
    {
        $due = $this->getDueIn($today->copy()->startOfMonth());
        return $due->lte($today) ? $due : $this->getDueIn($today->copy()->startOfMonth()->subMonth());
    }

    /**
     * Gets the date the order is due in a month
     * @param Carbon $month The first of the month
     * @return Carbon The order's day in that month, or its last day when the month is shorter
     */
    private function getDueIn(Carbon $month): Carbon
    {
        return $month->copy()->day(min($this->day, $month->daysInMonth));
    }
}
