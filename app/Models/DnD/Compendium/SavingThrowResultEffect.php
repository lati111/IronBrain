<?php

namespace App\Models\DnD\Compendium;

use App\Models\DnD\Compendium\Interfaces\DndCompendiumModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An effect triggered by the result of a saving throw
 * @inheritdoc
 * @property string saving_throw_uuid The uuid of the saving throw that triggers the effect
 * @property string effect_uuid The uuid of the effect that is triggered
 * @property int result_type The result that triggers the effect, as one of the results below
 */
class SavingThrowResultEffect extends DndCompendiumModel
{
    /** @inheritdoc */
    public const string TABLE_NAME = 'dnd__compendium_saving_throw_result_effect';
    /** @inheritdoc */
    protected $table = self::TABLE_NAME;

    /** @inheritdoc */
    protected $casts = [
        'result_type' => 'integer',
    ];

    //| Results

    public const int RESULT_FAILURE = 0;
    public const int RESULT_SUCCESS = 1;

    //| Relationships

    /**
     * The relationship for the saving throw that triggers the effect
     * @return BelongsTo
     */
    public function SavingThrow(): BelongsTo {
        return $this->belongsTo(SavingThrow::class, 'saving_throw_uuid', 'uuid');
    }

    /**
     * The relationship for the effect that is triggered
     * @return BelongsTo
     */
    public function Effect(): BelongsTo {
        return $this->belongsTo(Effect::class, 'effect_uuid', 'uuid');
    }
}
