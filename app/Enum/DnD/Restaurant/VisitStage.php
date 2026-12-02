<?php

namespace App\Enum\DnD\Restaurant;

/** The stages of a customer's visit, which follow each other as they eat and decide whether to stay */
class VisitStage
{
    /** Eating what was ordered, until it is all eaten */
    public const string EATING = 'eating';
    /** Staying on for another meal, which they order at their moment */
    public const string ORDERING = 'ordering';
    /** Done for this visit, leaving once their stay is over */
    public const string FINAL = 'final';
    /** Waiting for the bill to be taken and settled, after which they leave */
    public const string BILL = 'bill';
    /** Done and ready to go, waiting at the table for the owner to say who of the group leaves */
    public const string LEAVING = 'leaving';

    /**
     * Gets every stage
     * @return string[] The stages
     */
    public static function all(): array
    {
        return [self::EATING, self::ORDERING, self::FINAL, self::BILL, self::LEAVING];
    }
}
