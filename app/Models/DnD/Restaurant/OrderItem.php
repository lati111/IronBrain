<?php

namespace App\Models\DnD\Restaurant;

use App\Models\DnD\Restaurant\Interfaces\DndRestaurantModel;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A single portion of a recipe within an order
 * @inheritdoc
 * @property string order_uuid The uuid of the order the entry is part of
 * @property integer round Which round of the order it was ordered in
 * @property string|null recipe_uuid The uuid of the recipe ordered, or null when the recipe was deleted
 * @property string|null customer_uuid The uuid of the customer it is for, or null when for the table as a whole
 * @property string name The name of the recipe when it was ordered
 * @property float price The price of the recipe when it was ordered
 * @property Carbon|null served_at When the portion was brought to the table, in the restaurant's time
 * @property Carbon|null consumed_at When the portion was eaten, in the restaurant's time
 * @property float consume_progress How many minutes of the portion's consume time have been eaten
 * @property float|null satisfaction How satisfied the customer was with the portion and the service together, from 1
 *                                   to 5, rated once the order is finished
 * @property float|null meal_satisfaction How satisfied the customer was with the meal alone, rated once served
 * @property float|null quality The quality of the portion served, kept for the bill as its plate is gone once eaten
 * @property array|null quality_stages What each stage of the meal added to that quality, keyed by stage
 * @property bool dismissed Whether the customer was sent away by the players before the order was done
 */
class OrderItem extends DndRestaurantModel
{
    /** @inheritdoc */
    public const string TABLE_NAME = 'dnd__restaurant_order_item';
    /** @inheritdoc */
    protected $table = self::TABLE_NAME;

    /** @var int How many minutes a portion takes to eat when its recipe is gone */
    public const int DEFAULT_CONSUME_TIME = 10;

    /** @inheritdoc */
    protected $casts = [
        'round'     => 'integer',
        'price'     => 'float',
        'served_at'   => 'datetime',
        'consumed_at' => 'datetime',
        'consume_progress' => 'float',
        'satisfaction' => 'float',
        'meal_satisfaction' => 'float',
        'quality' => 'float',
        'quality_stages' => 'array',
        'dismissed' => 'boolean',
    ];

    /**
     * Gets how many minutes of eating the portion takes at normal speed
     * @return int The consume time of its recipe, or the default when the recipe is gone
     */
    public function getConsumeTime(): int
    {
        return $this->Recipe?->consume_time ?? self::DEFAULT_CONSUME_TIME;
    }

    //| Relationships

    /**
     * The relationship for the order the entry is part of
     * @return BelongsTo
     */
    public function Order(): BelongsTo {
        return $this->belongsTo(Order::class, 'order_uuid', 'uuid');
    }

    /**
     * The relationship for the recipe that was ordered, which is gone when the recipe was deleted
     * @return BelongsTo
     */
    public function Recipe(): BelongsTo {
        return $this->belongsTo(Recipe::class, 'recipe_uuid', 'uuid');
    }

    /**
     * The relationship for the customer the entry is for
     * @return BelongsTo
     */
    public function Customer(): BelongsTo {
        return $this->belongsTo(Customer::class, 'customer_uuid', 'uuid');
    }

    /**
     * The relationship for the plated portion that was brought for this entry
     * @return HasOne
     */
    public function ServedMeal(): HasOne {
        return $this->hasOne(ServedMeal::class, 'order_item_uuid', 'uuid');
    }
}
