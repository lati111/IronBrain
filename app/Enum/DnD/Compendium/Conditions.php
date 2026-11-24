<?php

namespace App\Enum\DnD\Compendium;

/**
 * The conditions an effect can give a creature
 */
class Conditions
{
    public const BLINDED = 'BLINDED';
    public const CHARMED = 'CHARMED';
    public const DEAFENED = 'DEAFENED';
    public const EXHAUSTION = 'EXHAUSTION';
    public const FRIGHTENED = 'FRIGHTENED';
    public const GRAPPLED = 'GRAPPLED';
    public const INCAPACITATED = 'INCAPACITATED';
    public const INVISIBLE = 'INVISIBLE';
    public const PARALYZED = 'PARALYZED';
    public const PETRIFIED = 'PETRIFIED';
    public const POISONED = 'POISONED';
    public const PRONE = 'PRONE';
    public const RESTRAINED = 'RESTRAINED';
    public const STUNNED = 'STUNNED';
    public const UNCONSCIOUS = 'UNCONSCIOUS';

    /**
     * Gets the codes of all conditions
     * @return string[] The condition codes
     */
    public static function all(): array
    {
        return array_values((new \ReflectionClass(self::class))->getConstants());
    }
}
