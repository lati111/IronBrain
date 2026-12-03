<?php

namespace App\Models\DnD\Restaurant\Traits;

use Carbon\Carbon;

/**
 * How a finished meal or plated portion ages, from the moment it finished: it is fresh for a while, old once it has
 * been servable for as long as its recipe says, and expired once it can no longer be served. A hot or cold dish also
 * loses its temperature from the moment it leaves a cooker
 * @property string $recipe_uuid The uuid of the recipe the meal is of
 * @property Carbon|null $finished_at When the meal finished cooking, in the restaurant's time
 * @property Carbon|null $cooled_at When it left the cooker, or null while it is in one
 * @property integer $fresh_for_bonus Added to the recipe's fresh for time, in minutes
 * @property Carbon|null $expires_at When it expires, in the restaurant's time
 */
trait Perishable
{
    /** @var float The share of its quality a dish loses once it has gone completely lukewarm */
    public const float MAX_TEMPERATURE_LOSS = 0.5;

    /**
     * Checks whether it has been servable for as long as its recipe says, which makes it old
     * @param Carbon $now The restaurant's current time
     * @return bool Whether it is old
     */
    public function isOldAt(Carbon $now): bool
    {
        $hours = $this->Recipe->servable_for;
        return $this->finished_at !== null && $hours > 0 && $now->gte($this->finished_at->copy()->addHours($hours));
    }

    /**
     * Gets how fresh it still is, counted from when it finished
     * @param Carbon $now The restaurant's current time
     * @return float The share of its fresh time left, from 0 to 1
     */
    public function getFreshness(Carbon $now): float
    {
        $minutes = $this->Recipe->fresh_for + $this->fresh_for_bonus;
        if ($this->finished_at === null || $minutes <= 0) {
            return 0.0;
        }

        $passed = ($now->getTimestamp() - $this->finished_at->getTimestamp()) / 60;
        return round(min(1, max(0, 1 - $passed / $minutes)), 4);
    }

    /**
     * Gets the quality it adds when served, which is the recipe's fresh bonus by how fresh it still is
     * @param Carbon $now The restaurant's current time
     * @return float The bonus quality
     */
    public function getFreshBonus(Carbon $now): float
    {
        return round($this->Recipe->fresh_bonus * $this->getFreshness($now), 2);
    }

    /**
     * Gets how hot or cold it still is. It is at its best while it is in a cooker, and from the moment it left one
     * goes to lukewarm over the recipe's hot or cold for time
     * @param Carbon $now The restaurant's current time
     * @return float|null The share of its temperature left, from 0 to 1, or null for a dish that is neither hot nor cold
     */
    public function getHeat(Carbon $now): ?float
    {
        if ($this->Recipe->temperature === null) {
            return null;
        }

        if ($this->cooled_at === null) {
            return 1.0;
        }

        $minutes = $this->Recipe->temperature_for;
        if ($minutes <= 0) {
            return 0.0;
        }

        $passed = ($now->getTimestamp() - $this->cooled_at->getTimestamp()) / 60;
        return round(min(1, max(0, 1 - $passed / $minutes)), 4);
    }

    /**
     * Checks whether a hot or cold dish has lost its temperature altogether
     * @param Carbon $now The restaurant's current time
     * @return bool Whether it is lukewarm
     */
    public function isLukewarmAt(Carbon $now): bool
    {
        $heat = $this->getHeat($now);
        return $heat !== null && $heat <= 0;
    }

    /**
     * Gets the quality it loses for no longer being at its best temperature, up to half of its quality once lukewarm
     * @param float $quality The quality it would have at its best temperature
     * @param Carbon $now The restaurant's current time
     * @return float The quality lost, not below 0
     */
    public function getTemperatureLoss(float $quality, Carbon $now): float
    {
        $heat = $this->getHeat($now);
        if ($heat === null || $quality <= 0) {
            return 0.0;
        }

        return round($quality * self::MAX_TEMPERATURE_LOSS * (1 - $heat), 2);
    }

    /**
     * Checks whether it has expired, which makes it unservable
     * @param Carbon $now The restaurant's current time
     * @return bool Whether it has expired
     */
    public function isSpoiledAt(Carbon $now): bool
    {
        return $this->expires_at !== null && $now->gte($this->expires_at);
    }
}
