<?php

namespace App\Enum\DnD\Compendium;

class Elements
{
    public const ACID = 'ACID';
    public const BLUDGEONING = 'BLUDGEONING';
    public const COLD = 'COLD';
    public const FIRE = 'FIRE';
    public const FORCE = 'FORCE';
    public const LIGHTNING = 'LIGHTNING';
    public const NECROTIC = 'NECROTIC';
    public const PIERCING = 'PIERCING';
    public const POISON = 'POISON';
    public const PSYCHIC = 'PSYCHIC';
    public const RADIANT = 'RADIANT';
    public const SLASHING = 'SLASHING';
    public const THUNDER = 'THUNDER';

    /**
     * Gets the codes of all elements
     * @return string[] The element codes
     */
    public static function all(): array
    {
        return array_values((new \ReflectionClass(self::class))->getConstants());
    }
}
