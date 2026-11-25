<?php

namespace App\Service\DnD\Compendium;

use App\Models\DnD\Compendium\ResistanceModifier;

class CompendiumFactory
{
    /** Create or get a resistance modifier
     * @param string $element The element to be modified
     * @param int $stage The amount of stages the resistance should be modified by, or the damage taken off when it is
     * damage reduction
     * @param int|null $cap The grade the modifier can't take the resistance past, or null to leave it uncapped
     * @param bool $isReduction Whether it takes the stage off the damage taken, rather than changing the resistance
     * @return ResistanceModifier The modifier
     */
    public static function getOrCreateResistanceModifier(string $element, int $stage, ?int $cap = null, bool $isReduction = false): ResistanceModifier
    {
        // Uncapped, an increase can go up to greater resistance and a reduction down to greater vulnerability
        $cap ??= $stage < 0 ? -ResistanceModifier::MAX_GRADE : ResistanceModifier::MAX_GRADE;

        return ResistanceModifier::firstOrCreate([
            'element' => $element,
            'stage' => $stage,
            'cap' => $cap,
            'is_reduction' => $isReduction,
        ]);
    }
}
