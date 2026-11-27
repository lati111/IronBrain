<?php

namespace App\Models\DnD\Restaurant;

use App\Models\DnD\Restaurant\Interfaces\RestaurantDataModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A group of guests on the guestlist that is expected to visit the restaurant together
 * @inheritdoc
 * @property \Carbon\Carbon date The day of the restaurant's calendar the group is expected on
 * @property string phase The phase of the day the group is expected in, one of the GuestPhase constants
 * @property \Carbon\Carbon|null arrives_at When the group arrives at the entrance during service, in the restaurant's time
 * @property \Carbon\Carbon|null added_at When the group was last sent to the entrance, in the restaurant's time
 */
class GuestGroup extends RestaurantDataModel
{
    /** @inheritdoc */
    public const string TABLE_NAME = 'dnd__restaurant_guest_group';
    /** @inheritdoc */
    protected $table = self::TABLE_NAME;

    /** @inheritdoc */
    protected $casts = [
        'date' => 'date:Y-m-d',
        'arrives_at' => 'datetime',
        'added_at' => 'datetime',
    ];

    //| Relationships

    /**
     * The relationship for the guests in the group
     * @return HasMany
     */
    public function Guests(): HasMany {
        return $this->hasMany(Guest::class, 'group_uuid', 'uuid');
    }
}
