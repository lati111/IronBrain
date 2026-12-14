<?php

namespace App\Models\DnD\Restaurant;

use App\Enum\DnD\Restaurant\CookerType;
use App\Models\DnD\Restaurant\Interfaces\RestaurantDataModel;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @inheritdoc
 * @property string|null parent_uuid The uuid of the base recipe this is a variant of, if any. A variant's own stats and
 *                                   components are its base recipe's with its changes applied
 * @property string name The display name of the recipe
 * @property string type What kind of recipe it is, such as a meal
 * @property string|null category The category of the recipe, which other recipes can require any meal of
 * @property CookerType|null cooker_type The type of cooker the dish is cooked in, or null for none, which skips cooking
 * @property string|null tags The tags of the recipe, comma separated, such as vegetarian
 * @property string|null description The description of the recipe
 * @property float price The price the recipe sells for
 * @property integer portions How many portions making the recipe once produces
 * @property integer difficulty How difficult the recipe is to make
 * @property integer prep_time How long the recipe takes to prepare, in minutes
 * @property integer cooking_time How long the recipe takes to cook, in minutes
 * @property integer consume_time How long a portion takes to eat at normal speed, in minutes
 * @property float plating_speed How many minutes plating a portion takes, which may be a fraction
 * @property integer servable_for How long the dish is servable for, in hours, after which it is old. 0 never gets old
 * @property integer fresh_for How long the dish stays fresh once finished, in minutes
 * @property integer fresh_bonus The quality a fresh dish adds when served, less as it gets less fresh
 * @property string|null temperature Whether the dish is served hot or cold, or null for any temperature
 * @property integer temperature_for How long the dish stays hot or cold once it leaves a cooker, in minutes
 * @property integer temperature_time How long the dish takes on a cooker to get hot or cold again, in minutes
 * @property integer reheat_penalty The quality lost by reheating a dish that had gone fully lukewarm
 * @property integer expires_in After how long the dish expires and can no longer be served, in days. 0 never expires
 * @property bool on_menu Whether the recipe is on the menu, which guests who order from the menu only stay within
 * @property array|null variant_changes For a variant, what it changes about its base recipe: the stats it adds as
 *                                      stats, the components it adds as add and those it takes away as remove, both
 *                                      per list of VARIANT_LISTS
 */
class Recipe extends RestaurantDataModel
{
    /** @inheritdoc */
    public const string TABLE_NAME = 'dnd__restaurant_recipe';
    /** @inheritdoc */
    protected $table = self::TABLE_NAME;

    /** @var string The dish is served hot, so it cools off once out of a cooker */
    public const string TEMPERATURE_HOT = 'hot';
    /** @var string The dish is served cold, so it warms up once out of a cooker */
    public const string TEMPERATURE_COLD = 'cold';

    /** @var string[] The stats a variant adds to its base recipe's */
    public const array VARIANT_STATS = ['price', 'portions', 'difficulty', 'prep_time', 'cooking_time', 'consume_time', 'servable_for', 'fresh_for', 'fresh_bonus', 'temperature_for', 'temperature_time', 'reheat_penalty', 'expires_in'];

    /** @var string[] The lists a variant can add to or take away from its base recipe's */
    public const array VARIANT_LISTS = ['ingredients', 'equipment', 'byproducts', 'categories', 'meals'];

    /** @inheritdoc */
    protected $casts = [
        'cooker_type'       => CookerType::class,
        'variant_changes'   => 'array',
        'price'             => 'float',
        'portions'          => 'integer',
        'difficulty'        => 'integer',
        'prep_time'         => 'integer',
        'cooking_time'      => 'integer',
        'consume_time'      => 'integer',
        'plating_speed'     => 'float',
        'servable_for'      => 'integer',
        'fresh_for'         => 'integer',
        'fresh_bonus'       => 'integer',
        'temperature_for'   => 'integer',
        'temperature_time'  => 'integer',
        'reheat_penalty'    => 'integer',
        'expires_in'        => 'integer',
        'on_menu'           => 'boolean',
    ];

    /**
     * Gets when a dish expires, which is after the recipe's expires in days from when it finished
     * @param Carbon $finishedAt When the dish finished, in the restaurant's time
     * @return Carbon|null When it expires, or null when it never does
     */
    public function getExpiry(Carbon $finishedAt): ?Carbon
    {
        return $this->expires_in > 0 ? $finishedAt->copy()->addDays($this->expires_in) : null;
    }

    /**
     * Gets the tags of the recipe
     * @return string[] The tags, lowercase
     */
    public function getTags(): array
    {
        return self::splitTags($this->tags);
    }

    /**
     * Gets the tags of the recipe together with those of the ingredients it takes
     * @return string[] The tags, lowercase and without duplicates
     */
    public function getAllTags(): array
    {
        $inherited = $this->Ingredients->flatMap(fn (Ingredient $ingredient) => $ingredient->getTags())->all();
        return array_values(array_unique(array_merge($this->getTags(), $inherited)));
    }

    /**
     * Splits comma separated tags
     * @param string|null $tags The tags as typed
     * @return string[] The tags, lowercase and without duplicates
     */
    public static function splitTags(?string $tags): array
    {
        $split = array_map(fn (string $tag) => mb_strtolower(trim($tag)), explode(',', $tags ?? ''));
        return array_values(array_unique(array_filter($split, fn (string $tag) => $tag !== '')));
    }

    /**
     * Describes what a variant changes about its base recipe: what it adds to each stat, the components it adds in
     * the same form as the recipe's own lists, and what it takes away from each list
     * @return array|null The changes, or null when the recipe is no variant
     */
    public function describeVariantChanges(): ?array
    {
        if ($this->parent_uuid === null) {
            return null;
        }

        $changes = $this->variant_changes ?? [];
        $added = fn (string $list) => collect($changes['add'][$list] ?? [])
            ->map(fn (array $attributes, $uuid) => array_merge(['uuid' => (string) $uuid], $attributes))->values()->all();

        return [
            'stats' => array_merge(array_fill_keys(self::VARIANT_STATS, 0), $changes['stats'] ?? []),
            'ingredients' => $added('ingredients'),
            'equipment' => $added('equipment'),
            'byproducts' => $added('byproducts'),
            'categories' => collect($changes['add']['categories'] ?? [])
                ->map(fn ($amount, $category) => ['category' => (string) $category, 'amount' => (float) $amount])->values()->all(),
            'meals' => array_values($changes['add']['meals'] ?? []),
            'removed' => array_merge(array_fill_keys(self::VARIANT_LISTS, []), $changes['remove'] ?? []),
        ];
    }

    //| Relationships

    /**
     * The relationship for the base recipe this is a variant of
     * @return BelongsTo
     */
    public function Parent(): BelongsTo {
        return $this->belongsTo(Recipe::class, 'parent_uuid', 'uuid');
    }

    /**
     * The relationship for the variants of this recipe
     * @return HasMany
     */
    public function Variants(): HasMany {
        return $this->hasMany(Recipe::class, 'parent_uuid', 'uuid');
    }

    /**
     * The relationship for the ingredient entries of this recipe
     * @return HasMany
     */
    public function RecipeIngredients(): HasMany {
        return $this->hasMany(RecipeIngredient::class, 'recipe_uuid', 'uuid');
    }

    /**
     * The relationship for the ingredients of this recipe, with the amount on the pivot
     * @return BelongsToMany
     */
    public function Ingredients(): BelongsToMany {
        return $this->belongsToMany(Ingredient::class, RecipeIngredient::TABLE_NAME, 'recipe_uuid', 'ingredient_uuid', 'uuid', 'uuid')
            ->using(RecipeIngredient::class)
            ->withPivot('uuid', 'amount')
            ->withTimestamps();
    }

    /**
     * The relationship for the ingredients this recipe takes by category, any ingredient of which will do
     * @return HasMany
     */
    public function RecipeCategories(): HasMany {
        return $this->hasMany(RecipeCategory::class, 'recipe_uuid', 'uuid');
    }

    /**
     * The relationship for the other meals this recipe takes, of a specific recipe or of any recipe of a category
     * @return HasMany
     */
    public function RecipeMeals(): HasMany {
        return $this->hasMany(RecipeMeal::class, 'recipe_uuid', 'uuid');
    }

    /**
     * The relationship for the byproduct entries of this recipe
     * @return HasMany
     */
    public function RecipeByproducts(): HasMany {
        return $this->hasMany(RecipeByproduct::class, 'recipe_uuid', 'uuid');
    }

    /**
     * The relationship for the ingredients produced as byproducts of this recipe, with the amount on the pivot
     * @return BelongsToMany
     */
    public function Byproducts(): BelongsToMany {
        return $this->belongsToMany(Ingredient::class, RecipeByproduct::TABLE_NAME, 'recipe_uuid', 'ingredient_uuid', 'uuid', 'uuid')
            ->using(RecipeByproduct::class)
            ->withPivot('uuid', 'amount')
            ->withTimestamps();
    }

    /**
     * The relationship for the equipment entries of this recipe
     * @return HasMany
     */
    public function RecipeEquipment(): HasMany {
        return $this->hasMany(RecipeEquipment::class, 'recipe_uuid', 'uuid');
    }

    /**
     * The relationship for the equipment required by this recipe, with the amount on the pivot
     * @return BelongsToMany
     */
    public function Equipment(): BelongsToMany {
        return $this->belongsToMany(Equipment::class, RecipeEquipment::TABLE_NAME, 'recipe_uuid', 'equipment_uuid', 'uuid', 'uuid')
            ->using(RecipeEquipment::class)
            ->withPivot('uuid', 'amount')
            ->withTimestamps();
    }
}
