<?php

namespace App\Models\DnD\Restaurant;

use App\Models\DnD\Restaurant\Interfaces\RestaurantDataModel;

/**
 * Something that happened during a service, which is listed in the event log
 * @inheritdoc
 * @property string label What happened
 * @property string|null subject_type What the event opens, one of the SUBJECT constants, or null when it opens nothing
 * @property string|null subject_uuid The uuid of the order, bill, meal or customer the event is about
 * @property \Carbon\Carbon happened_at When it happened, in the restaurant's time
 * @property boolean cleared Whether the owner moved the clock on since, which takes it off the notifications
 */
class Event extends RestaurantDataModel
{
    /** @inheritdoc */
    public const string TABLE_NAME = 'dnd__restaurant_event';
    /** @inheritdoc */
    protected $table = self::TABLE_NAME;

    public const string SUBJECT_ORDER = 'order';
    public const string SUBJECT_BILL = 'bill';
    public const string SUBJECT_MEAL = 'meal';
    public const string SUBJECT_CUSTOMER = 'customer';

    /** @inheritdoc */
    protected $casts = [
        'happened_at' => 'datetime',
        'cleared'     => 'boolean',
    ];
}
