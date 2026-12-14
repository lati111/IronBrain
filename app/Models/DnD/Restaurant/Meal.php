<?php

namespace App\Models\DnD\Restaurant;

use App\Enum\DnD\Restaurant\WorkStation;
use App\Models\DnD\Restaurant\Interfaces\RestaurantDataModel;
use App\Models\DnD\Restaurant\Traits\Perishable;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A meal being made in the kitchen from a recipe. Whether a cooking meal is done, and whether a meal has spoiled,
 * follows from comparing its timers to the restaurant's current time
 * @inheritdoc
 * @property string recipe_uuid The uuid of the recipe the meal is made from
 * @property string status The stored status: planned, prepped, cooking or serving
 * @property integer portions_left How many portions are left to be plated once cooked
 * @property integer|null quality What the cook rolled for how well the meal turned out, set once it is finished
 * @property integer quality_bonus The bonus quality added by boosts
 * @property integer prep_quality The true quality added by the prep quality of the best employee at prep
 * @property integer prep_equipment_bonus The bonus quality added by the equipment it was prepped with
 * @property float prep_multiplier The true quality added by the multiplier of the equipment it was prepped with, on
 *                                 the quality it had from prep
 * @property integer fresh_for_bonus Added to the recipe's fresh for time by boosts, in minutes
 * @property integer ingredient_quality The bonus quality of the ingredients it was made with, added up
 * @property integer ingredient_difficulty The difficulty of the ingredients it was made with, added up, which adds to
 *                                         the difficulty of the recipe
 * @property integer equipment_bonus The bonus quality added by the cooker and the equipment it was cooked with
 * @property float cooking_multiplier The true quality added by the multiplier of the cooker and the equipment it was
 *                                    cooked with, on the quality it had when put in
 * @property float cooking_minutes How many minutes the meal has been cooked for, in the restaurant's time
 * @property float cooking_absent How many of those minutes no cook was there
 * @property float cooking_skill The cooking quality of the cooks over the cooking, added up per minute
 * @property float burnt The true quality lost while it was done in the cooker without a cook
 * @property bool unattended Whether no cook was there when the meal finished cooking, which is what makes it burn
 * @property string|null cooker_uuid The uuid of the cooker the meal is in, while cooking
 * @property integer|null cooker_slot Which piece of the cooker the meal occupies, from 1
 * @property float conversion_rate The percentage of the quality kept by the cooker modifier it was cooked with, 100 without
 * @property Carbon|null cooking_ends_at When the meal is done cooking, in the restaurant's time. While it is still
 *                                     cooking this is when it will be done at the speed it goes, worked out again as
 *                                     the clock moves or its speed changes
 * @property float cooking_progress How many minutes of cooking have been done, at normal speed
 * @property Carbon|null finished_at When the meal finished cooking, in the restaurant's time, which its freshness and
 *                                  age count from
 * @property Carbon|null cooled_at When the meal left its cooker, which its temperature counts from, or null while it is
 *                                 in one
 * @property array|null quality_sources Who and what the quality came from: the prepper, the equipment of the prep and
 *                                      cooking stages as name, bonus and multiplier, and the minutes each cook cooked
 * @property float|null reheat_minutes How many minutes of cooking a reheat needs while the meal is being reheated, or
 *                                     null the first time it cooks
 * @property float reheat_loss The true quality lost to being reheated, added up
 * @property Carbon|null expires_at When the meal expires and can no longer be served, in the restaurant's time
 * @property array|null consumed The ingredients taken from storage, as storage_uuid, ingredient_uuid and amount
 * @property array|null equipment The recipe's equipment when planned, as equipment_uuid, amount, stage and container
 * @property array|null supplied How many portions of other meals have been put in, keyed by the uuid of the recipe's
 *                                requirement they fulfil
 * @property array|null carried_equipment Equipment carried over from meals put in, kept in use for this meal's cooking,
 *                                        as amounts keyed by equipment uuid
 * @property bool cooking_settled Whether the equipment used for cooking has been released after the cooking finished
 */
class Meal extends RestaurantDataModel
{
    use Perishable;

    /** @var string Ingredients have been taken from storage, but the meal hasn't been prepared yet */
    public const string STATUS_PLANNED = 'planned';
    /** @var string The meal has been prepared and can be put in a cooker */
    public const string STATUS_PREPPED = 'prepped';
    /** @var string The meal is in a cooker. Once the cooking timer has passed it is done */
    public const string STATUS_COOKING = 'cooking';
    /** @var string Derived: the meal is in a cooker and has finished cooking */
    public const string STATUS_DONE = 'done';
    /** @var string The meal has been taken out of the cooker to be served */
    public const string STATUS_SERVING = 'serving';

    /**
     * @var string[] The stages that add to the true quality, which has to meet the difficulty before the recipe's
     *               difficulty is taken off it. The rest is bonus quality
     */
    public const array TRUE_STAGES = ['prep', 'prep_multiplier', 'cooking_multiplier', 'cooking', 'roll', 'absence', 'conversion', 'burnt'];

    /** @inheritdoc */
    public const string TABLE_NAME = 'dnd__restaurant_meal';
    /** @inheritdoc */
    protected $table = self::TABLE_NAME;

    /** @inheritdoc */
    protected $casts = [
        'portions_left'   => 'integer',
        'quality'         => 'integer',
        'quality_bonus'   => 'integer',
        'ingredient_quality' => 'integer',
        'fresh_for_bonus' => 'integer',
        'equipment_bonus' => 'integer',
        'prep_quality'    => 'integer',
        'prep_equipment_bonus' => 'integer',
        'prep_multiplier' => 'float',
        'cooking_multiplier' => 'float',
        'ingredient_difficulty' => 'integer',
        'burnt'           => 'float',
        'unattended'      => 'boolean',
        'cooking_minutes' => 'float',
        'cooking_absent'  => 'float',
        'cooking_skill'   => 'float',
        'cooking_progress' => 'float',
        'cooker_slot'     => 'integer',
        'conversion_rate' => 'float',
        'cooking_ends_at' => 'datetime',
        'finished_at'     => 'datetime',
        'cooled_at'       => 'datetime',
        'reheat_minutes'  => 'float',
        'reheat_loss'     => 'float',
        'expires_at'      => 'datetime',
        'consumed'        => 'array',
        'quality_sources' => 'array',
        'equipment'       => 'array',
        'supplied'        => 'array',
        'carried_equipment' => 'array',
        'cooking_settled' => 'boolean',
    ];

    /**
     * Gets the status of the meal at a moment in the restaurant, where a cooking meal past its timer is done
     * @param Carbon $now The restaurant's current time
     * @return string The status
     */
    public function getStatusAt(Carbon $now): string
    {
        if ($this->status === self::STATUS_COOKING && $this->cooking_ends_at !== null && $now->gte($this->cooking_ends_at)) {
            return self::STATUS_DONE;
        }

        return $this->status;
    }

    /**
     * Checks whether the meal is finished at a moment in the restaurant: done cooking, or ready to serve
     * @param Carbon $now The restaurant's current time
     * @return bool Whether it is finished
     */
    public function isFinishedAt(Carbon $now): bool
    {
        return in_array($this->getStatusAt($now), [self::STATUS_DONE, self::STATUS_SERVING], true);
    }

    /**
     * Gets what each stage added to the quality so far, in the order they happen. The cooking adds the cooks' quality
     * for the share of the time they were there, and the time nobody was takes that share off the true quality. Last the
     * recipe's difficulty is taken off
     * @return array<string, float> The quality added, keyed by stage, where the TRUE_STAGES add to the true quality
     */
    public function getQualityStages(): array
    {
        $cooking = $this->cooking_minutes > 0 ? $this->cooking_skill / $this->cooking_minutes : 0.0;
        $absent = $this->cooking_minutes > 0 ? $this->cooking_absent / $this->cooking_minutes : 0.0;
        $true = $this->prep_quality + $this->prep_multiplier + $this->cooking_multiplier + $cooking + ($this->quality ?? 0);

        return [
            'prep' => (float) $this->prep_quality,
            'prep_equipment' => (float) $this->prep_equipment_bonus,
            'prep_multiplier' => (float) $this->prep_multiplier,
            'cooking_equipment' => (float) $this->equipment_bonus,
            'cooking_multiplier' => (float) $this->cooking_multiplier,
            'cooking' => round($cooking, 2),
            'roll' => (float) ($this->quality ?? 0),
            'absence' => round(-max(0.0, $true) * $absent, 2),
            'conversion' => round(-max(0.0, $true) * (1 - ($this->conversion_rate ?? 100) / 100), 2),
            'burnt' => -$this->burnt,
            'reheated' => (float) -$this->reheat_loss,
            'boosts' => (float) $this->quality_bonus,
            'ingredients' => (float) $this->ingredient_quality,
            'difficulty' => (float) -$this->Recipe->difficulty,
        ];
    }

    /**
     * Gets where the quality came from, to explain what each stage added
     * @return array The prepper's name, the equipment of the prep and cooking stages, the share of the cooking time
     *               each cook was there as a percentage keyed by name, and the percentage nobody was there
     */
    public function getQualitySources(): array
    {
        $sources = $this->quality_sources ?? [];
        $minutes = $this->cooking_minutes;
        $sources['cooks'] = $minutes > 0 ? array_map(fn (float $cooked) => round($cooked / $minutes * 100), $sources['cooks'] ?? []) : [];
        $sources['absent'] = $minutes > 0 ? round($this->cooking_absent / $minutes * 100) : 0;

        return $sources;
    }

    /**
     * Gets the difficulty the true quality has to meet: the recipe's, with what its ingredients add
     * @return int The difficulty
     */
    public function getDifficulty(): int
    {
        return $this->Recipe->difficulty + $this->ingredient_difficulty;
    }

    /**
     * Checks whether the meal turned out substandard: its true quality falls short of its difficulty, so it can't be
     * served. This is only known once the cook rolled for it
     * @return bool Whether it is substandard
     */
    public function isSubstandard(): bool
    {
        if ($this->quality === null) {
            return false;
        }

        $true = array_sum(array_intersect_key($this->getQualityStages(), array_flip(self::TRUE_STAGES)));
        return $true < $this->getDifficulty();
    }

    /**
     * Gets the quality the meal is served at: its true quality less the recipe's difficulty, with its bonus quality
     * added
     * @return float|null The quality, or null when the cook hasn't rolled for it yet
     */
    public function getServedQuality(): ?float
    {
        if ($this->quality === null) {
            return null;
        }

        return round(array_sum($this->getQualityStages()), 2);
    }

    /**
     * Gets how many minutes of cooking the meal needs: the recipe's cooking time, or what a reheat needs
     * @return float The minutes at normal speed
     */
    public function getCookingTime(): float
    {
        return $this->reheat_minutes ?? (float) $this->Recipe->cooking_time;
    }

    //| Relationships

    /**
     * The relationship for the jobs of the cooks moving the meal to or from a cooker
     * @return HasMany
     */
    public function Moves(): HasMany {
        return $this->hasMany(Work::class, 'meal_uuid', 'uuid')->where('station', WorkStation::MOVING->value);
    }

    /**
     * The relationship for the recipe the meal is made from
     * @return BelongsTo
     */
    public function Recipe(): BelongsTo {
        return $this->belongsTo(Recipe::class, 'recipe_uuid', 'uuid');
    }

    /**
     * The relationship for the cooker the meal is in
     * @return BelongsTo
     */
    public function Cooker(): BelongsTo {
        return $this->belongsTo(Cooker::class, 'cooker_uuid', 'uuid');
    }

    //| Getters

    /**
     * Get the recipe the meal is made from
     * @return Recipe
     */
    public function getRecipe(): Recipe
    {
        /** @var Recipe $recipe */
        $recipe = $this->Recipe()->first();
        return $recipe;
    }
}
