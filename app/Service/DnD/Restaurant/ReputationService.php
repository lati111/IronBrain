<?php

namespace App\Service\DnD\Restaurant;

use App\Models\DnD\Restaurant\OrderItem;
use App\Models\DnD\Restaurant\Restaurant;

/**
 * Keeps the reputation of a restaurant, which moves towards what its customers rate it and drops when they are
 * dismissed. It does not affect anything yet
 */
class ReputationService
{
    /** @var float The lowest reputation */
    public const float MIN = 1;
    /** @var float The highest reputation */
    public const float MAX = 5;
    /** @var float The share of the way to a rating that the reputation moves */
    public const float RATING_WEIGHT = 0.05;
    /** @var float How much the reputation drops when a customer is dismissed */
    public const float DISMISSED_PENALTY = 0.1;

    /**
     * Moves the reputation towards the ratings of portions that were just rated, one after the other
     * @param Restaurant $restaurant The restaurant
     * @param iterable<OrderItem> $items The rated portions
     */
    public function rate(Restaurant $restaurant, iterable $items): void
    {
        $reputation = $restaurant->reputation;
        foreach ($items as $item) {
            $reputation += ($item->satisfaction - $reputation) * self::RATING_WEIGHT;
        }

        $this->set($restaurant, $reputation);
    }

    /**
     * Lowers the reputation for a customer that was dismissed
     * @param Restaurant $restaurant The restaurant
     */
    public function dismiss(Restaurant $restaurant): void
    {
        $this->set($restaurant, $restaurant->reputation - self::DISMISSED_PENALTY);
    }

    /**
     * Saves a reputation, kept between the lowest and highest
     * @param Restaurant $restaurant The restaurant
     * @param float $reputation The new reputation
     */
    private function set(Restaurant $restaurant, float $reputation): void
    {
        $restaurant->reputation = round(min(self::MAX, max(self::MIN, $reputation)), 2);
        $restaurant->save();
    }
}
