<?php

namespace App\Models\DnD\Restaurant;

use App\Models\DnD\Restaurant\Interfaces\RestaurantDataModel;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An order placed at a table, made up of an entry for each portion of a recipe ordered
 * @inheritdoc
 * @property string|null table_uuid The uuid of the table the order was placed at
 * @property integer group The group of the table the order is for, as each group at a table orders on its own
 * @property string status taking while the waiter takes it, open, fulfilled once every entry is served, finished
 *                         once paid for, or cancelled
 * @property integer round Which round of ordering the order is on, as a table that orders again adds a round
 * @property array|null rounds When each earlier round was ordered and how long it could take, in the restaurant's time
 * @property string|null service_uuid The uuid of the service the order was placed during
 * @property float total_price What the items of the order are worth together
 * @property float tip What the table gives on top of the price, in bits
 * @property float discount What is taken off the price, in bits
 * @property integer wait_offset How many minutes the table may wait for its food before the service suffers
 * @property integer entrance_wait How many minutes the table waited at the entrance before being seated
 * @property float clean_bonus How much the clean table they were seated at adds to the satisfaction of the group
 * @property float order_wait How many minutes the table waited for the waiter to come take the order
 * @property integer substitutions How many recipes of the table's auto-orders were swapped for another when taking it
 * @property integer removals How many parts of the table's auto-orders couldn't be accepted and were taken off
 * @property float service_minutes How many minutes the order has been going
 * @property float hospitality_minutes Those minutes added up times the hospitality of the waiter at the time
 * @property float workload_minutes Those minutes added up times the share of the service lost to the waiter's other
 *                                  tables at the time
 * @property float crowd_minutes Those minutes added up times how many other groups shared the table at the time
 * @property Carbon ordered_at When the table ordered the current round, in the restaurant's time: once the waiter is
 *                           done taking it, or while they still are, when they went to take it
 * @property Carbon|null fulfilled_at When the last entry was served, in the restaurant's time
 * @property Carbon|null eaten_at When the last entry was eaten, in the restaurant's time
 * @property Carbon|null bill_requested_at When the table asked for the bill, in the restaurant's time
 * @property Carbon|null bill_taken_at When the waiter arrived with the bill, in the restaurant's time
 * @property Carbon|null paid_at When the order's money went into the shift total, in the restaurant's time
 */
class Order extends RestaurantDataModel
{
    /** @var string The waiter is still taking the order */
    public const string STATUS_TAKING = 'taking';
    /** @var string The waiter has taken the order, and what was ordered has yet to be noted down */
    public const string STATUS_TAKEN = 'taken';
    /** @var string Some of the entries still have to be served */
    public const string STATUS_OPEN = 'open';
    /** @var string Every entry has been served, and the meal is being eaten */
    public const string STATUS_FULFILLED = 'fulfilled';
    /** @var string The order has been paid for, and the table is done */
    public const string STATUS_FINISHED = 'finished';
    /** @var string The order was called off, and nothing is paid for it */
    public const string STATUS_CANCELLED = 'cancelled';
    /** @var string[] The statuses of orders that are still being served or eaten */
    public const array ACTIVE_STATUSES = [self::STATUS_TAKING, self::STATUS_TAKEN, self::STATUS_OPEN, self::STATUS_FULFILLED];
    /** @var int How many minutes a table may wait for its food before the service suffers, unless set otherwise */
    public const int DEFAULT_WAIT_OFFSET = 10;

    /** @inheritdoc */
    public const string TABLE_NAME = 'dnd__restaurant_order';
    /** @inheritdoc */
    protected $table = self::TABLE_NAME;

    /** @inheritdoc */
    protected $attributes = ['round' => 1, 'group' => 1];

    /** @inheritdoc */
    protected $casts = [
        'total_price'  => 'float',
        'tip'          => 'float',
        'discount'     => 'float',
        'group'        => 'integer',
        'round'        => 'integer',
        'rounds'      => 'array',
        'wait_offset'  => 'integer',
        'entrance_wait' => 'integer',
        'clean_bonus'  => 'float',
        'order_wait'   => 'float',
        'substitutions' => 'integer',
        'removals'     => 'integer',
        'service_minutes' => 'float',
        'hospitality_minutes' => 'float',
        'workload_minutes' => 'float',
        'crowd_minutes' => 'float',
        'ordered_at'   => 'datetime',
        'fulfilled_at' => 'datetime',
        'eaten_at' => 'datetime',
        'bill_requested_at' => 'datetime',
        'bill_taken_at' => 'datetime',
        'paid_at'      => 'datetime',
    ];

    /**
     * Narrows orders down to those whose waiter is still to note down what the current round holds, because they are
     * still taking it or have taken it without anything noted down
     * @param Builder $query The query
     */
    public function scopeBeingTaken(Builder $query): void
    {
        $query->whereIn('status', [self::STATUS_TAKING, self::STATUS_TAKEN])->whereDoesntHave('Items',
            fn (Builder $items) => $items->whereColumn(OrderItem::TABLE_NAME . '.round', self::TABLE_NAME . '.round'));
    }

    /**
     * Adds a round to the order for a table that orders again. The round before is kept as it was ordered, and the
     * order is taken again from the start
     * @param Carbon $at When the waiter goes to take it, in the restaurant's time
     */
    public function startRound(Carbon $at): void
    {
        $this->rounds = [...($this->rounds ?? []), [
            'ordered_at' => $this->ordered_at->format('Y-m-d H:i:s'),
            'wait_offset' => $this->wait_offset,
        ]];
        $this->round++;
        $this->status = self::STATUS_TAKING;
        $this->ordered_at = $at;
        $this->wait_offset = self::DEFAULT_WAIT_OFFSET;
        $this->fulfilled_at = null;
        $this->eaten_at = null;
        $this->bill_requested_at = null;
        $this->bill_taken_at = null;
        $this->save();
    }

    /**
     * Takes the current round off the order again, going back to the round before it as it was ordered. Its entries
     * have to be removed already, and the status is worked out by recalculating. Does not save
     */
    public function endRound(): void
    {
        $rounds = $this->rounds;
        $previous = array_pop($rounds);
        $this->rounds = $rounds === [] ? null : $rounds;
        $this->round--;
        $this->status = self::STATUS_OPEN;
        $this->ordered_at = Carbon::parse($previous['ordered_at']);
        $this->wait_offset = $previous['wait_offset'];
    }

    /**
     * Gets what the table pays for the order: the price of its items, less the discount, plus the tip
     * @return float The amount in bits, never below zero
     */
    public function getPayable(): float
    {
        return max(0.0, round($this->total_price - $this->discount + $this->tip, 2));
    }

    /**
     * Recalculates what the items are worth, and whether the order is fulfilled: it is once everything is served, and
     * becomes open again when items are added that still have to be served. An order still being taken, or taken but
     * not noted down yet, stays so.
     * Does not save
     * @param Carbon $now The restaurant's current time
     */
    public function recalculate(Carbon $now): void
    {
        $this->total_price = round((float) $this->Items()->sum('price'), 2);
        if ($this->status === self::STATUS_TAKING || $this->status === self::STATUS_TAKEN) {
            return;
        }

        if ($this->Items()->whereNull('served_at')->exists()) {
            $this->status = self::STATUS_OPEN;
            $this->fulfilled_at = null;
        } elseif ($this->status !== self::STATUS_FULFILLED) {
            $this->status = self::STATUS_FULFILLED;
            $this->fulfilled_at = $now;
        }
    }

    /**
     * Whether the order is still being served or eaten, so it can be changed
     * @return bool Whether it is active
     */
    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE_STATUSES, true);
    }

    /**
     * Gets a query for the customers seated in the group of the table the order is for
     * @return Builder The query
     */
    public function getMembers(): Builder
    {
        return Customer::where('table_uuid', $this->table_uuid)->where('table_group', $this->group);
    }

    //| Relationships

    /**
     * The relationship for the entries of the order
     * @return HasMany
     */
    public function Items(): HasMany {
        return $this->hasMany(OrderItem::class, 'order_uuid', 'uuid');
    }

    /**
     * The relationship for the table the order was placed at
     * @return BelongsTo
     */
    public function Table(): BelongsTo {
        return $this->belongsTo(Table::class, 'table_uuid', 'uuid');
    }
}
