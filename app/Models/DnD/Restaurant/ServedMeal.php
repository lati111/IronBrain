<?php

namespace App\Models\DnD\Restaurant;

use App\Models\DnD\Restaurant\Interfaces\RestaurantDataModel;
use App\Models\DnD\Restaurant\Traits\Perishable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A plated portion of a cooked meal. It holds the recipe's serving equipment until the meal has been eaten
 * @inheritdoc
 * @property string recipe_uuid The uuid of the recipe the portion is of
 * @property string|null order_item_uuid The uuid of the order entry it was brought for, or null while waiting
 * @property array|null equipment The serving equipment in use, as equipment_uuid and amount
 * @property float|null quality The quality of the meal the portion was plated from, with what its serving equipment adds
 * @property array|null quality_stages What each stage of the meal added to the quality, keyed by stage
 * @property \Carbon\Carbon|null finished_at When the meal it was plated from finished cooking, in the restaurant's time
 * @property \Carbon\Carbon|null cooled_at When the portion left its cooker, in the restaurant's time
 * @property integer fresh_for_bonus Added to the recipe's fresh for time by boosts on the meal, in minutes
 * @property \Carbon\Carbon|null expires_at When the portion expires and can no longer be served, in the restaurant's time
 */
class ServedMeal extends RestaurantDataModel
{
    use Perishable;

    /** @inheritdoc */
    public const string TABLE_NAME = 'dnd__restaurant_served_meal';
    /** @inheritdoc */
    protected $table = self::TABLE_NAME;

    /** @inheritdoc */
    protected $casts = [
        'equipment'  => 'array',
        'quality'    => 'float',
        'quality_stages' => 'array',
        'finished_at' => 'datetime',
        'cooled_at'  => 'datetime',
        'fresh_for_bonus' => 'integer',
        'expires_at' => 'datetime',
    ];

    //| Relationships

    /**
     * The relationship for the recipe the portion is of
     * @return BelongsTo
     */
    public function Recipe(): BelongsTo {
        return $this->belongsTo(Recipe::class, 'recipe_uuid', 'uuid');
    }

    /**
     * The relationship for the order entry it was brought for
     * @return BelongsTo
     */
    public function OrderItem(): BelongsTo {
        return $this->belongsTo(OrderItem::class, 'order_item_uuid', 'uuid');
    }
}
