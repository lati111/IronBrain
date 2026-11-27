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
 * @property bool prefer_prepared Whether the guest goes for meals that are already cooking or cooked
 * @property array|null auto_order The options the guest orders by themselves, each with a recipe_uuid or criteria
 *                                 (type, category, tags), and a budget for the option
 * @property array|null meals The budget and chance of the lunch and extended meals, keyed by meal
 * @property bool manual_order Whether the guest orders at the table, ignoring their own order
 */
class GuestPreset extends RestaurantDataModel
{
    /** @inheritdoc */
    public const string TABLE_NAME = 'dnd__restaurant_guest_preset';
    /** @inheritdoc */
    protected $table = self::TABLE_NAME;

    /** @inheritdoc */
    protected $casts = [
        'tip_expectation' => 'integer',
        'tip_rate' => 'float',
        'tip_cap' => 'float',
        'phases' => 'array',
        'rarity' => 'integer',
        'budget' => 'float',
        'prefer_prepared' => 'boolean',
        'auto_order' => 'array',
        'meals' => 'array',
        'manual_order' => 'boolean',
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
