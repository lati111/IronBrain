<?php

namespace App\Models\DnD\Compendium;

use App\Models\DnD\Compendium\Interfaces\DndCompendiumModel;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * An action that can be taken by a creature
 * @inheritdoc
 * @property string name The display name for this action
 * @property int type What kind of action it is, as one of the types below
 * @property string description The description for this action
 * @property int limit_type How often the action can be used, as one of the limits below
 * @property string|null limit_uses How many times it can be used per rest, as a formula, for limits per rest
 * @property int|null recharge_min The lowest roll of the die that recharges the action, for actions that recharge
 * @property int|null recharge_max The highest roll of the die that recharges the action, for actions that recharge
 * @property int|null recharge_die The sides of the die rolled to recharge the action, such as 6 for a d6
 * @property int legendary_cost How many of the creature's legendary actions it spends, for legendary actions
 */
class Action extends DndCompendiumModel
{
    /** @inheritdoc */
    public const string TABLE_NAME = 'dnd__compendium_action';
    /** @inheritdoc */
    protected $table = self::TABLE_NAME;

    /** @inheritdoc */
    protected $casts = [
        'type' => 'integer',
        'limit_type' => 'integer',
        'recharge_min' => 'integer',
        'recharge_max' => 'integer',
        'recharge_die' => 'integer',
        'legendary_cost' => 'integer',
    ];

    //| Types

    public const int TYPE_FREE = 0;
    public const int TYPE_ACTION = 1;
    public const int TYPE_BONUS = 2;
    /** Taken when its trigger happens, outside of the creature's turn */
    public const int TYPE_REACTION = 3;
    /** Spends the creature's legendary actions, which it regains at the start of its turn */
    public const int TYPE_LEGENDARY = 4;

    /** How many legendary actions a legendary action can cost at most */
    public const int MAX_LEGENDARY_COST = 10;

    //| Limits

    /** The action can be used as often as the creature likes */
    public const int LIMIT_NONE = 0;
    /** The action can be used a number of times, and comes back on a short or long rest */
    public const int LIMIT_SHORT_REST = 1;
    /** The action can be used a number of times, and comes back on a long rest */
    public const int LIMIT_LONG_REST = 2;
    /** The action can be used once, and comes back when a roll at the start of the creature's turn is high enough */
    public const int LIMIT_RECHARGE = 3;

    /** The dice that can be rolled to recharge an action */
    public const array RECHARGE_DICE = [2, 4, 6, 8, 10, 12, 20, 100];

    //| Relationships

    /**
     * The relationship for the effect links of this action
     * @return HasMany
     */
    public function Effects(): HasMany {
        return $this->hasMany(ActionEffect::class, 'action_uuid', 'uuid');
    }

    /**
     * The relationship for what triggers the action, which only reactions have
     * @return HasOne
     */
    public function Trigger(): HasOne {
        return $this->hasOne(ReactionTrigger::class, 'action_uuid', 'uuid');
    }

    /**
     * The relationship used to retrieve the action costs
     * @return HasMany The action cost relationship
     */
    public function costs(): HasMany {
        return $this->hasMany(ActionCost::class, 'action_uuid', 'uuid')
            ->jointable(Resource::getTableName(), ActionCost::getTableName(), 'resource_uuid', '=', 'uuid')
            ->select([
                sprintf('%s.action_uuid', ActionCost::getTableName()),
                sprintf('%s.resource_uuid', ActionCost::getTableName()),
                sprintf('%s.code as resource_code', Resource::getTableName()),
                sprintf('%s.cost_formula', ActionCost::getTableName()),
            ]);
    }
}
