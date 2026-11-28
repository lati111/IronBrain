<?php

namespace App\Models\DnD\Restaurant;

use App\Models\DnD\Restaurant\Interfaces\RestaurantDataModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A saved random guest, which stands in for a guest that is made up anew each time its group is sent to the entrance
 * @inheritdoc
 * @property string name The name every customer made from the preset has
 * @property string|null hidden_name What players know them as until their name is revealed
 * @property string|null description A description of the guest
 * @property integer tip_expectation How satisfied, from 1 to 5, a portion has to leave the guest for them to tip for it
 * @property float tip_rate What the guest tips for a portion, as a percentage of its price, for each satisfaction from
 *                          their expectation on
 * @property float tip_cap The most the guest tips for an order, in bits
 * @property string[]|null phases The phases the guest can be filled into a day in, or null for any
 * @property int rarity From 1 for the most common guest to 10 for the rarest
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
class GuestPreset extends RestaurantDataModel
{
    /** @inheritdoc */
    public const string TABLE_NAME = 'dnd__restaurant_guest_preset';
    /** @inheritdoc */
    protected $table = self::TABLE_NAME;

    /** @inheritdoc */
    protected $attributes = [
        'tip_expectation' => 1,
        'tip_rate' => 5,
        'tip_cap' => 20,
        'rarity' => 3,
    ];

    /** @inheritdoc */
    protected $casts = [
        'tip_expectation' => 'integer',
        'tip_rate' => 'float',
        'tip_cap' => 'float',
        'phases' => 'array',
        'rarity' => 'integer',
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
     * The relationship for the random guests on the guestlist that use the preset
     * @return HasMany
     */
    public function Guests(): HasMany {
        return $this->hasMany(Guest::class, 'preset_uuid', 'uuid');
    }
}
