<?php

namespace App\Enum\DnD\Compendium;

use App\Models\DnD\Compendium\Statblock;
use Illuminate\Support\Str;

/**
 * The variables that can be used in the formulas and descriptions of traits, which take the value of the creature that
 * has the trait. The page works the values out from the kind and field of each, and the cheatsheet lists them
 */
class Variables
{
    /** @var string The kind of a variable that is a field of the creature as it is */
    public const string FIELD = 'field';
    /** @var string The kind of a variable that is text, which can be written out but not calculated with */
    public const string TEXT = 'text';
    /** @var string The kind of a variable that is the modifier of an ability score */
    public const string MODIFIER = 'modifier';
    /** @var string The kind of a variable that is the bonus of an ability's saving throw */
    public const string SAVE = 'save';
    /** @var string The kind of a variable that is a field of the creature holding a formula, which comes to its value */
    public const string FORMULA = 'formula';

    /**
     * Gets every variable
     * @return array[] The names a variable can be written as with the first being the usual one, its group, its
     * description, its kind and the field of the creature it is worked out from
     */
    public static function all(): array
    {
        $variables = [
            self::make(['NAME', 'CREATURE_NAME'], 'General', 'The name of the creature, which only works in descriptions', self::TEXT, 'name'),
            self::make(['PROF', 'PROFICIENCY', 'PROFICIENCY_BONUS'], 'General', 'The proficiency bonus of the creature', self::FIELD, 'proficiency_bonus'),
            self::make(['HP', 'MAX_HP', 'HIT_POINTS'], 'General', 'The hit points of the creature', self::FIELD, 'base_hp'),
            self::make(['AC', 'ARMOR_CLASS'], 'General', 'The armor class of the creature', self::FORMULA, 'base_ac'),
            self::make(['LEGENDARY', 'LEGENDARY_ACTIONS'], 'General', 'How many legendary actions the creature can take between its turns', self::FIELD, 'legendary_actions'),
        ];

        foreach (Statblock::ABILITIES as $column => $short) {
            $long = Str::upper(Str::after($column, 'base_'));
            $label = Str::lower($long);

            $variables[] = self::make([$short, $long . '_MODIFIER'], 'Abilities', "The modifier of the creature's $label", self::MODIFIER, $column);
            $variables[] = self::make([$short . '_SCORE', $long . '_SCORE'], 'Abilities', "The $label score of the creature", self::FIELD, $column);
            $variables[] = self::make([$short . '_SAVE', $long . '_SAVE'], 'Abilities', "The bonus of the creature's $label saving throws, which includes its proficiency", self::SAVE, $column);
        }

        foreach (Statblock::SPEEDS as $column => $label) {
            $variables[] = self::make(['MOVEMENT_' . Str::upper($label)], 'Movement', 'The ' . Str::lower($label) . ' speed of the creature in feet, 0 when it has none', self::FIELD, $column);
        }

        return $variables;
    }

    /**
     * @param string[] $names The names the variable can be written as
     */
    private static function make(array $names, string $group, string $description, string $kind, string $field): array
    {
        return ['names' => $names, 'group' => $group, 'description' => $description, 'kind' => $kind, 'field' => $field];
    }
}
