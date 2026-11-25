<?php

namespace App\Models\DnD\Compendium;

use App\Models\DnD\Compendium\Interfaces\DndCompendiumModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What triggers a reaction. Kept as data rather than text so reactions that can be used can be offered when the event
 * happens
 * @inheritdoc
 * @property string action_uuid The reaction it triggers
 * @property string event What happens, as one of the events of the reaction triggers enum
 * @property string|null tag What narrows the event down, such as "melee", "athletics" or an element or condition code
 * @property string target Who it happens to, as one of the targets of the reaction triggers enum
 * @property int|null range_ft How far away it can happen, in feet, or null for any distance
 * @property string|null timing When during the roll the reaction happens, for events that come with a roll
 * @property string|null custom The condition written out, for triggers that are triggered by hand
 */
class ReactionTrigger extends DndCompendiumModel
{
    /** @inheritdoc */
    public const string TABLE_NAME = 'dnd__compendium_reaction_trigger';
    /** @inheritdoc */
    protected $table = self::TABLE_NAME;

    /** @inheritdoc */
    protected $casts = [
        'range_ft' => 'integer',
    ];

    //| Relationships

    /**
     * The relationship for the reaction this triggers
     * @return BelongsTo
     */
    public function Action(): BelongsTo {
        return $this->belongsTo(Action::class, 'action_uuid', 'uuid');
    }
}
