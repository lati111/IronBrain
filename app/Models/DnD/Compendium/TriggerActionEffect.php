<?php

namespace App\Models\DnD\Compendium;

use App\Models\DnD\Compendium\Interfaces\DndCompendiumModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Triggers an action from an effect, such as a hit that lets the creature make another attack
 * @inheritdoc
 * @property string effect_uuid The uuid of the effect that triggers the action
 * @property string action_uuid The uuid of the action that is triggered
 */
class TriggerActionEffect extends DndCompendiumModel
{
    /** @inheritdoc */
    public const string TABLE_NAME = 'dnd__compendium_trigger_action_effect';
    /** @inheritdoc */
    protected $table = self::TABLE_NAME;

    //| Relationships

    /**
     * The relationship for the effect that triggers the action
     * @return BelongsTo
     */
    public function Effect(): BelongsTo {
        return $this->belongsTo(Effect::class, 'effect_uuid', 'uuid');
    }

    /**
     * The relationship for the action that is triggered
     * @return BelongsTo
     */
    public function Action(): BelongsTo {
        return $this->belongsTo(Action::class, 'action_uuid', 'uuid');
    }
}
