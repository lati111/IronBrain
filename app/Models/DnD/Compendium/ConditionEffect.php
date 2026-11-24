<?php

namespace App\Models\DnD\Compendium;

use App\Models\DnD\Compendium\Interfaces\DndCompendiumModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An effect that gives a creature a condition for a while, such as being poisoned until the start of its next turn
 * @inheritdoc
 * @property string effect_uuid The uuid of the effect this condition belongs to
 * @property string condition The code of the condition, as listed in the conditions enum
 * @property int duration How long the condition lasts, as one of the durations below
 * @property int|null duration_amount How many rounds, minutes or hours the condition lasts, for counted durations
 */
class ConditionEffect extends DndCompendiumModel
{
    /** @inheritdoc */
    public const string TABLE_NAME = 'dnd__compendium_condition_effect';
    /** @inheritdoc */
    protected $table = self::TABLE_NAME;

    //| Durations

    /** Until something removes it */
    public const int UNTIL_REMOVED = 0;
    /** Until the start of the next turn of the creature that has the condition */
    public const int UNTIL_START_OF_TURN = 1;
    /** Until the end of the next turn of the creature that has the condition */
    public const int UNTIL_END_OF_TURN = 2;
    /** Until the start of the next turn of the creature that gave the condition */
    public const int UNTIL_START_OF_SOURCE_TURN = 3;
    /** Until the end of the next turn of the creature that gave the condition */
    public const int UNTIL_END_OF_SOURCE_TURN = 4;
    /** For a number of rounds */
    public const int ROUNDS = 5;
    /** For a number of minutes */
    public const int MINUTES = 6;
    /** For a number of hours */
    public const int HOURS = 7;

    /** The durations that last a number of rounds, minutes or hours, which need that number */
    public const array COUNTED_DURATIONS = [self::ROUNDS, self::MINUTES, self::HOURS];
    /** The longest any duration is counted for */
    public const int MAX_AMOUNT = 1000;

    //| Relationships

    /**
     * The relationship for the effect this condition belongs to
     * @return BelongsTo
     */
    public function Effect(): BelongsTo {
        return $this->belongsTo(Effect::class, 'effect_uuid', 'uuid');
    }
}
