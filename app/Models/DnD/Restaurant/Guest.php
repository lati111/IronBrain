<?php

namespace App\Models\DnD\Restaurant;

use App\Models\DnD\Restaurant\Interfaces\RestaurantDataModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A guest on the guestlist of a day, who is either an existing customer or a random guest. A customer is moved to the
 * entrance when their group is sent there, taking their name and tips from the customer and the order from the guest. A
 * random guest takes everything from their preset, and arrives as a new customer
 * @inheritdoc
 * @property string|null group_uuid The uuid of the group the guest belongs to, or null when they are in none
 * @property \Carbon\Carbon date The day of the restaurant's calendar the guest is expected on
 * @property string phase The phase of the day the guest is expected in, one of the GuestPhase constants
 * @property string|null customer_uuid The uuid of the customer the guest is
 * @property string|null preset_uuid The uuid of the preset a random guest is made from
 * @property int quantity How many customers a random guest arrives as, together
 * @property float|null budget The most the guest spends in total, tips included, or null when there is no limit
 * @property string kitchen_preference How much the guest goes for meals that are already cooking or cooked, one of the
 *                                  KitchenPreference constants
 * @property string sales_preference How much the guest goes for meals that are on sale, one of the SalesPreference
 *                                  constants
 * @property string menu_preference Whether the guest only orders what is on the menu, one of the MenuPreference
 *                                  constants
 * @property array|null auto_order The options the guest orders by themselves, each with a recipe_uuid or criteria
 *                                 (type, category, tags), and a budget for the option
 * @property array|null meals The budget and chance of the lunch and extended meals, keyed by meal
 * @property bool manual_order Whether the guest orders at the table, ignoring their own order
 * @property int stay_min The fewest minutes the guest stays for, from when they arrive
 * @property int stay_max The most minutes the guest stays for, from when they arrive
 * @property int extension_min The fewest minutes the guest extends their stay by
 * @property int extension_max The most minutes the guest extends their stay by
 * @property int max_stay How many minutes the guest stays at the most, however often they extend their stay
 */
class Guest extends RestaurantDataModel
{
    /** @inheritdoc */
    public const string TABLE_NAME = 'dnd__restaurant_guest';
    /** @inheritdoc */
    protected $table = self::TABLE_NAME;

    /** The most customers a random guest can arrive as */
    public const int MAX_QUANTITY = 20;

    /** @inheritdoc */
    protected $casts = [
        'date' => 'date:Y-m-d',
        'quantity' => 'integer',
        'budget' => 'float',
        'auto_order' => 'array',
        'meals' => 'array',
        'manual_order' => 'boolean',
        'stay_min' => 'integer',
        'stay_max' => 'integer',
        'extension_min' => 'integer',
        'extension_max' => 'integer',
        'max_stay' => 'integer',
    ];

    //| Relationships

    /**
     * The relationship for the group the guest belongs to
     * @return BelongsTo
     */
    public function Group(): BelongsTo {
        return $this->belongsTo(GuestGroup::class, 'group_uuid', 'uuid');
    }

    /**
     * The relationship for the customer the guest is
     * @return BelongsTo
     */
    public function Customer(): BelongsTo {
        return $this->belongsTo(Customer::class, 'customer_uuid', 'uuid');
    }

    /**
     * The relationship for the preset a random guest is made from
     * @return BelongsTo
     */
    public function Preset(): BelongsTo {
        return $this->belongsTo(GuestPreset::class, 'preset_uuid', 'uuid');
    }
}
