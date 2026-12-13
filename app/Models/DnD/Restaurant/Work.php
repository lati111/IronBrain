<?php

namespace App\Models\DnD\Restaurant;

use App\Enum\DnD\Restaurant\WorkStation;
use App\Models\DnD\Restaurant\Interfaces\RestaurantDataModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A job queued in a work area: prepping a meal, converting an ingredient, or cleaning pieces of equipment. Jobs are worked on in order, by all
 * employees in the work area together
 * @inheritdoc
 * @property WorkStation station The work area the job is queued in
 * @property string|null meal_uuid The uuid of the meal being prepped
 * @property string|null equipment_uuid The uuid of the equipment being cleaned
 * @property integer amount How many pieces of the equipment are being cleaned
 * @property string|null table_uuid The uuid of the table a waiter's job is for, done by whoever waits it, or that is
 *                                  cleaned
 * @property string|null employee_uuid The uuid of the employee cleaning the table, or of the helper who took over the
 *                                      trip of a waiter
 * @property string|null order_uuid The uuid of the order the waiter is taking
 * @property string|null served_meal_uuid The uuid of the plated portion the waiter is bringing
 * @property string|null customer_uuid The uuid of the customer the waiter is seating
 * @property integer|null seat The seat at the table the customer is taken to
 * @property integer|null group The group the customer is put in at the table
 * @property string|null carrier_uuid The uuid of the waiter's job of the trip this plate is carried along on, which is done for all of them at once
 * @property bool clearing Whether the trip takes eaten plates back to the kitchen, instead of bringing them to the table
 * @property bool billing Whether the trip takes the bill of the order, instead of taking the order itself
 * @property string|null input_uuid The uuid of the ingredient being converted in the prep area
 * @property float|null input_amount How much of the ingredient is being converted
 * @property string|null output_uuid The uuid of the ingredient it is converted into
 * @property float|null output_amount How much of that ingredient it makes
 * @property array|null consumed The ingredients the conversion took, as given by InventoryService::takeForCooking
 * @property float work How many minutes the job takes in total at normal speed
 * @property float progress How many minutes of the job have been done at normal speed
 * @property integer order The place of the job in the queue of its work area
 */
class Work extends RestaurantDataModel
{
    /** @inheritdoc */
    public const string TABLE_NAME = 'dnd__restaurant_work';
    /** @inheritdoc */
    protected $table = self::TABLE_NAME;

    /** @inheritdoc */
    protected $casts = [
        'station'  => WorkStation::class,
        'clearing' => 'boolean',
        'billing'  => 'boolean',
        'group'    => 'integer',
        'amount'   => 'integer',
        'input_amount'  => 'float',
        'output_amount' => 'float',
        'consumed' => 'array',
        'work'     => 'float',
        'progress' => 'float',
        'order'    => 'integer',
    ];

    /**
     * Gets how many minutes of the job are left at normal speed
     * @return float The minutes left
     */
    public function getRemaining(): float
    {
        return max(0.0, round($this->work - $this->progress, 2));
    }

    /**
     * Whether the job is done, and only waits for the rest of its area's queue before it is cleared
     * @return bool Whether it is done
     */
    public function isFinished(): bool
    {
        return $this->getRemaining() <= 0;
    }

    //| Relationships

    /**
     * The relationship for the meal being prepped
     * @return BelongsTo
     */
    public function Meal(): BelongsTo {
        return $this->belongsTo(Meal::class, 'meal_uuid', 'uuid');
    }

    /**
     * The relationship for the ingredient being converted
     * @return BelongsTo
     */
    public function Input(): BelongsTo {
        return $this->belongsTo(Ingredient::class, 'input_uuid', 'uuid');
    }

    /**
     * The relationship for the ingredient it is converted into
     * @return BelongsTo
     */
    public function Output(): BelongsTo {
        return $this->belongsTo(Ingredient::class, 'output_uuid', 'uuid');
    }

    /**
     * The relationship for the table a waiter's job is for
     * @return BelongsTo
     */
    public function Table(): BelongsTo {
        return $this->belongsTo(Table::class, 'table_uuid', 'uuid');
    }

    /**
     * The relationship for the order the waiter is taking
     * @return BelongsTo
     */
    public function Order(): BelongsTo {
        return $this->belongsTo(Order::class, 'order_uuid', 'uuid');
    }

    /**
     * The relationship for the plated portion the waiter is bringing
     * @return BelongsTo
     */
    public function ServedMeal(): BelongsTo {
        return $this->belongsTo(ServedMeal::class, 'served_meal_uuid', 'uuid');
    }

    /**
     * The relationship for the job of the trip this plate is carried along on
     * @return BelongsTo
     */
    public function Carrier(): BelongsTo {
        return $this->belongsTo(Work::class, 'carrier_uuid', 'uuid');
    }

    /**
     * The relationship for the jobs of the plates carried along on this trip
     * @return HasMany
     */
    public function Carried(): HasMany {
        return $this->hasMany(Work::class, 'carrier_uuid', 'uuid')->orderBy('created_at');
    }

    /**
     * The relationship for the customer the waiter is seating
     * @return BelongsTo
     */
    public function Customer(): BelongsTo {
        return $this->belongsTo(Customer::class, 'customer_uuid', 'uuid');
    }

    /**
     * The relationship for the equipment being cleaned
     * @return BelongsTo
     */
    public function Equipment(): BelongsTo {
        return $this->belongsTo(Equipment::class, 'equipment_uuid', 'uuid');
    }
}
