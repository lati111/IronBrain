<?php

namespace App\Models\DnD\Restaurant;

use App\Enum\DnD\Restaurant\MenuPreference;
use App\Models\DnD\Restaurant\Interfaces\RestaurantDataModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/**
 * A customer that visits the restaurant. Players know them by their hidden name until whoever runs the restaurant
 * reveals their real one
 * @inheritdoc
 * @property string|null table_uuid The uuid of the table the customer is seated at, or null when not seated
 * @property integer|null seat The seat at the table the customer is seated on, from 1 up to its capacity
 * @property integer|null table_group The group the customer sits with at their table, which orders together
 * @property \Carbon\Carbon|null entered_at When the customer arrived at the entrance, in the restaurant's time, while
 *                                         they wait there to be seated
 * @property integer entrance_wait How many minutes the customer waited at the entrance, until it counts against the
 *                                 service of the next order at their table
 * @property float clean_bonus The clean bonus of the table they were seated at, until it counts for the next order at
 *                             their table
 * @property string name The real name of the customer
 * @property string|null hidden_name What players know the customer as until their name is revealed
 * @property bool revealed Whether players know the customer's real name
 * @property string|null description A description of the customer
 * @property integer tip_expectation How satisfied, from 1 to 5, a portion has to leave the customer for them to tip for it
 * @property float tip_rate What the customer tips for a portion, as a percentage of its price, for each satisfaction
 *                          from their expectation on
 * @property float tip_cap The most the customer tips for an order, in bits
 * @property float eating_speed How many minutes of a portion's consume time the customer gets through in a minute
 * @property float|null budget The most the customer spends in total, tips included, or null when there is no limit
 * @property string kitchen_preference How much the customer goes for meals that are already cooking or cooked, one of the
 *                                  KitchenPreference constants
 * @property string sales_preference How much the customer goes for meals that are on sale, one of the SalesPreference
 *                                  constants
 * @property string menu_preference Whether the customer only orders what is on the menu, one of the MenuPreference
 *                                  constants
 * @property array|null auto_order The options the customer orders by themselves, until their order is placed
 * @property array|null guest_order The budget, auto-order, meals and manual order the customer was last put on the
 *                               guestlist with, which a new guestlist entry starts from
 * @property array|null visit The visit the customer is on, from when they arrived to when they leave, or null when
 *                         they aren't at the restaurant. Managed by the VisitService
 * @property string|null guest_uuid The uuid of the random guest the customer arrived from. Such a customer is temporary,
 *                              and is deleted along with the guest
 * @property string|null guest_group_uuid The uuid of the guestlist group the customer arrived with, when it was more than one
 * @property integer visits How many times the customer left after a visit
 * @property integer ratings How many of the customer's portions were rated
 * @property float satisfaction_total What all of those ratings add up to
 * @property float tips_total What the customer tipped over all their visits, in bits
 * @property integer dismissals How many times the customer was dismissed
 */
class Customer extends RestaurantDataModel
{
    /** @var string What players know a customer as that has no hidden name, until their name is revealed */
    public const string UNKNOWN_NAME = 'Stranger';

    /** @var float The eating speed of a customer made from a guest preset, which has none of its own */
    public const float DEFAULT_EATING_SPEED = 1;

    /** @inheritdoc */
    public const string TABLE_NAME = 'dnd__restaurant_customer';
    /** @inheritdoc */
    protected $table = self::TABLE_NAME;

    /** @inheritdoc */
    protected $casts = [
        'entered_at' => 'datetime',
        'seat' => 'integer',
        'table_group' => 'integer',
        'entrance_wait' => 'integer',
        'clean_bonus' => 'float',
        'revealed' => 'boolean',
        'tip_expectation' => 'integer',
        'tip_rate' => 'float',
        'tip_cap' => 'float',
        'eating_speed' => 'float',
        'budget' => 'float',
        'auto_order' => 'array',
        'guest_order' => 'array',
        'visit' => 'array',
        'visits' => 'integer',
        'ratings' => 'integer',
        'satisfaction_total' => 'float',
        'tips_total' => 'float',
        'dismissals' => 'integer',
    ];

    /** @var array<string, bool> Whether the names of a restaurant's customers are hidden from the one looking, by restaurant and user */
    private static array $hiddenFor = [];

    //| Relationships

    /**
     * The relationship for the table the customer is seated at
     * @return BelongsTo
     */
    public function Table(): BelongsTo {
        return $this->belongsTo(Table::class, 'table_uuid', 'uuid');
    }

    //| Getters

    /**
     * Checks whether the customer orders a recipe, which they only do off the menu when they ignore it
     * @param Recipe $recipe The recipe
     * @return bool Whether they order it
     */
    public function ordersRecipe(Recipe $recipe): bool
    {
        return $recipe->on_menu || $this->menu_preference === MenuPreference::IGNORES;
    }

    /**
     * Get the table the customer is seated at. Not named getTable, as that would override Eloquent's getter for the
     * database table name
     * @return Table|null
     */
    public function getSeatedTable(): Table|null
    {
        /** @var Table|null $table */
        $table = $this->Table()->first();
        return $table;
    }

    /**
     * Gets the name the one looking knows the customer by: the real name for whoever runs the restaurant or once it is
     * revealed, and the hidden name for players before that
     * @return string The name
     */
    public function getShownName(): string
    {
        if ($this->revealed || !$this->isHiddenFromViewer()) {
            return $this->name;
        }

        return $this->hidden_name ?: self::UNKNOWN_NAME;
    }

    /**
     * Whether the one looking is a player of the restaurant, who doesn't know customers' real names until revealed
     */
    private function isHiddenFromViewer(): bool
    {
        $user = Auth::user();
        if ($user === null) {
            return false;
        }

        $key = $this->restaurant_uuid . ':' . $user->uuid;
        return self::$hiddenFor[$key] ??= Restaurant::find($this->restaurant_uuid)?->isPlayer($user) ?? false;
    }
}
