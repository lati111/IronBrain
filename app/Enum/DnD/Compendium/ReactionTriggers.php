<?php

namespace App\Enum\DnD\Compendium;

/**
 * What can trigger a reaction: an event that happens to a creature, who that creature is to the one reacting, and when
 * during the event the reaction happens. Kept apart from how they are shown so reactions that can be used can later be
 * offered on their own when such an event happens
 */
class ReactionTriggers
{
    //| Events

    public const ATTACKED = 'ATTACKED';
    public const HIT = 'HIT';
    public const MISSED = 'MISSED';
    public const SAVE_SUCCEEDED = 'SAVE_SUCCEEDED';
    public const SAVE_FAILED = 'SAVE_FAILED';
    public const ROLL = 'ROLL';
    public const DAMAGED = 'DAMAGED';
    public const SPELL_CAST = 'SPELL_CAST';
    public const ENTERS_RANGE = 'ENTERS_RANGE';
    public const LEAVES_RANGE = 'LEAVES_RANGE';
    public const DROPS_TO_ZERO = 'DROPS_TO_ZERO';
    public const HEALED = 'HEALED';
    public const GAINS_CONDITION = 'GAINS_CONDITION';
    public const TURN_START = 'TURN_START';
    public const TURN_END = 'TURN_END';
    /** A condition of its own, written out, which is triggered by hand */
    public const CUSTOM = 'CUSTOM';

    /** The tag narrows the event down to anything typed, such as "melee" or "athletics" */
    public const TAG_TEXT = 'text';
    /** The tag narrows the event down to an element */
    public const TAG_ELEMENT = 'element';
    /** The tag narrows the event down to a condition */
    public const TAG_CONDITION = 'condition';

    /**
     * The events, with how they read after who they happen to, what their tag can be and whether the moment of the
     * roll can be chosen
     */
    public const EVENTS = [
        self::ATTACKED => ['label' => 'is attacked', 'tag' => self::TAG_TEXT, 'timed' => true],
        self::HIT => ['label' => 'is hit by an attack', 'tag' => self::TAG_TEXT, 'timed' => true],
        self::MISSED => ['label' => 'is missed by an attack', 'tag' => self::TAG_TEXT, 'timed' => true],
        self::SAVE_SUCCEEDED => ['label' => 'succeeds on a saving throw', 'tag' => self::TAG_TEXT, 'timed' => true],
        self::SAVE_FAILED => ['label' => 'fails a saving throw', 'tag' => self::TAG_TEXT, 'timed' => true],
        self::ROLL => ['label' => 'makes a roll', 'tag' => self::TAG_TEXT, 'timed' => true],
        self::DAMAGED => ['label' => 'takes damage', 'tag' => self::TAG_ELEMENT, 'timed' => true],
        self::SPELL_CAST => ['label' => 'casts a spell', 'tag' => self::TAG_TEXT, 'timed' => false],
        self::ENTERS_RANGE => ['label' => 'moves into range', 'tag' => null, 'timed' => false],
        self::LEAVES_RANGE => ['label' => 'moves out of range', 'tag' => null, 'timed' => false],
        self::DROPS_TO_ZERO => ['label' => 'drops to 0 hit points', 'tag' => null, 'timed' => false],
        self::HEALED => ['label' => 'regains hit points', 'tag' => null, 'timed' => false],
        self::GAINS_CONDITION => ['label' => 'gains a condition', 'tag' => self::TAG_CONDITION, 'timed' => false],
        self::TURN_START => ['label' => 'starts its turn', 'tag' => null, 'timed' => false],
        self::TURN_END => ['label' => 'ends its turn', 'tag' => null, 'timed' => false],
        self::CUSTOM => ['label' => 'Other (triggered by hand)', 'tag' => null, 'timed' => false],
    ];

    //| Targets

    public const SELF = 'SELF';
    public const ALLY = 'ALLY';
    public const ENEMY = 'ENEMY';

    public const TARGETS = [self::SELF, self::ALLY, self::ENEMY];

    //| Timings

    /** Before the roll is made, such as to give the roll disadvantage */
    public const BEFORE_ROLL = 'BEFORE_ROLL';
    /** Once the roll is known, but before what it leads to is decided */
    public const AFTER_ROLL = 'AFTER_ROLL';
    /** Once what the roll leads to is decided */
    public const AFTER_RESULT = 'AFTER_RESULT';

    public const TIMINGS = [self::BEFORE_ROLL, self::AFTER_ROLL, self::AFTER_RESULT];

    /**
     * Gets everything the page needs to edit and show triggers
     * @return array The events by code, the targets and the timings
     */
    public static function all(): array
    {
        return [
            'events' => self::EVENTS,
            'targets' => self::TARGETS,
            'timings' => self::TIMINGS,
        ];
    }
}
