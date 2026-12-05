<?php

namespace App\Models\DnD\Restaurant;

use App\Enum\DnD\Restaurant\CookerType;
use App\Enum\DnD\Restaurant\EquipmentCategory;
use App\Models\DnD\Restaurant\Interfaces\RestaurantDataModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @inheritdoc
 * @property string|null parent_uuid The uuid of the parent equipment, if any
 * @property string name The display name of the equipment
 * @property string|null description The description of the equipment
 * @property EquipmentCategory category The category this equipment falls under
 * @property CookerType|null modifier_from The type of cooker a cooker modifier goes on, if it is one
 * @property CookerType|null modifier_to The type of cooker a cooker modifier makes that cooker act as, if it is one
 * @property float|null conversion_rate The percentage of the quality a meal keeps when cooked with this cooker modifier,
 *                                      where the rest is added to the cooking time. 80 means it takes 20% longer
 * @property float|null cleaning_time How long the equipment takes to clean, in minutes. Empty on a variant that takes it
 *                                    from its parent
 * @property integer|null quality_bonus What meals made with this equipment gain in quality, flat. Empty on a variant that
 *                                      takes it from its parent
 * @property float|null quality_multiplier The share of the quality a meal has when it reaches this equipment that it gains
 *                                         as true quality. It adds up with the equipment used with it, so 0.1 and 0.2 add
 *                                         30%. Empty on a variant that takes it from its parent
 * @property float|null size How much storage capacity a single piece of the equipment takes up. Empty on a variant that
 *                         takes it from its parent
 * @property bool requires_storage Whether this equipment must be placed in a storage space to be stored
 * @property integer amount_dirty How many pieces are dirty and need cleaning before they can be used, during service
 * @property integer amount_in_use How many pieces are being used by meals, during service
 */
class Equipment extends RestaurantDataModel
{
    /** @inheritdoc */
    public const string TABLE_NAME = 'dnd__restaurant_equipment';
    /** @inheritdoc */
    protected $table = self::TABLE_NAME;

    /** @inheritdoc */
    protected $casts = [
        'category'         => EquipmentCategory::class,
        'modifier_from'    => CookerType::class,
        'modifier_to'      => CookerType::class,
        'conversion_rate'  => 'float',
        'cleaning_time'    => 'float',
        'quality_bonus'    => 'integer',
        'quality_multiplier' => 'float',
        'size'             => 'float',
        'requires_storage' => 'boolean',
        'amount_dirty'     => 'integer',
        'amount_in_use'    => 'integer',
    ];

    //| Relationships

    /**
     * The relationship for the parent equipment
     * @return BelongsTo
     */
    public function Parent(): BelongsTo {
        return $this->belongsTo(Equipment::class, 'parent_uuid', 'uuid');
    }

    /**
     * The relationship for the child equipment
     * @return HasMany
     */
    public function Children(): HasMany {
        return $this->hasMany(Equipment::class, 'parent_uuid', 'uuid');
    }

    /**
     * The relationship for the recipes that require this equipment, with the amount on the pivot
     * @return BelongsToMany
     */
    public function Recipes(): BelongsToMany {
        return $this->belongsToMany(Recipe::class, RecipeEquipment::TABLE_NAME, 'equipment_uuid', 'recipe_uuid', 'uuid', 'uuid')
            ->using(RecipeEquipment::class)
            ->withPivot('uuid', 'amount')
            ->withTimestamps();
    }

    /**
     * The relationship for the storage spaces this equipment is stored in, with the amount on the pivot
     * @return BelongsToMany
     */
    public function Storages(): BelongsToMany {
        return $this->belongsToMany(Storage::class, StorageEquipment::TABLE_NAME, 'equipment_uuid', 'storage_uuid', 'uuid', 'uuid')
            ->using(StorageEquipment::class)
            ->withPivot('uuid', 'amount')
            ->withTimestamps();
    }

    /**
     * The relationship for the owned equipment entries for this equipment, used when it does not require storage
     * @return HasMany
     */
    public function Owned(): HasMany {
        return $this->hasMany(OwnedEquipment::class, 'equipment_uuid', 'uuid');
    }

    //| Getters

    /**
     * Get the parent equipment
     * @return Equipment|null
     */
    public function getParent(): Equipment|null
    {
        /** @var Equipment|null $parent */
        $parent = $this->Parent()->first();
        return $parent;
    }

    /**
     * Gets how much storage capacity a single piece takes up, from the parent when a variant leaves it empty
     * @return float The size
     */
    public function getSize(): float
    {
        return $this->inherit('size') ?? 1.0;
    }

    /**
     * Gets how long the equipment takes to clean, from the parent when a variant leaves it empty
     * @return float The time in minutes
     */
    public function getCleaningTime(): float
    {
        return $this->inherit('cleaning_time') ?? 0.0;
    }

    /**
     * Gets what meals made with this equipment gain in quality, from the parent when a variant leaves it empty
     * @return int The flat quality bonus
     */
    public function getQualityBonus(): int
    {
        return $this->inherit('quality_bonus') ?? 0;
    }

    /**
     * Gets the share of the quality that is gained as true quality, from the parent when a variant leaves it empty
     * @return float The quality multiplier
     */
    public function getQualityMultiplier(): float
    {
        return $this->inherit('quality_multiplier') ?? 0.0;
    }

    /**
     * Gets the percentage of the quality a cooker modifier keeps, from the parent when a variant leaves it empty
     * @return float The conversion rate, where 100 changes nothing
     */
    public function getConversionRate(): float
    {
        return $this->inherit('conversion_rate') ?? 100.0;
    }

    /**
     * Gets a stat of this equipment, or else of the equipment it is a variant of
     * @param string $stat The name of the stat
     * @return mixed The stat, or null when neither has it
     */
    private function inherit(string $stat): mixed
    {
        return $this->$stat ?? $this->Parent?->inherit($stat);
    }
}
