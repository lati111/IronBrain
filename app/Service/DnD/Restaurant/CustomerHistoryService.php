<?php

namespace App\Service\DnD\Restaurant;

use App\Models\DnD\Restaurant\Customer;
use App\Models\DnD\Restaurant\OrderItem;

/**
 * Keeps what recurring customers went through at the restaurant: their visits, what they rated, what they tipped and
 * how often they were dismissed
 */
class CustomerHistoryService
{
    /**
     * Counts a visit that ended
     * @param Customer $customer The customer that left
     */
    public function recordVisit(Customer $customer): void
    {
        Customer::where('uuid', $customer->uuid)->incrementEach(['visits' => 1]);
    }

    /**
     * Counts a dismissal
     * @param Customer $customer The customer that was dismissed
     */
    public function recordDismissal(Customer $customer): void
    {
        Customer::where('uuid', $customer->uuid)->incrementEach(['dismissals' => 1]);
    }

    /**
     * Adds portions that were just rated to the history of their customers. Portions for the table go without
     * @param iterable<OrderItem> $items The rated portions
     */
    public function recordRatings(iterable $items): void
    {
        $rated = collect($items)->whereNotNull('customer_uuid')->groupBy('customer_uuid');
        foreach ($rated as $uuid => $portions) {
            Customer::where('uuid', $uuid)->incrementEach(['ratings' => $portions->count(), 'satisfaction_total' => round($portions->sum('satisfaction'), 2)]);
        }
    }

    /**
     * Adds what customers tipped to their history
     * @param array<string, float> $tips What each customer tipped, by customer uuid
     */
    public function recordTips(array $tips): void
    {
        foreach ($tips as $uuid => $tip) {
            Customer::where('uuid', $uuid)->incrementEach(['tips_total' => round($tip, 2)]);
        }
    }

    /**
     * Describes the history of a customer
     * @param Customer $customer The customer
     * @return array|null The visits, average satisfaction, tips and dismissals, or null when the customer is temporary
     */
    public function describe(Customer $customer): ?array
    {
        if ($customer->guest_uuid !== null) return null;

        return [
            'visits' => $customer->visits,
            'satisfaction' => $customer->ratings === 0 ? null : round($customer->satisfaction_total / $customer->ratings, 1),
            'tips' => $customer->tips_total,
            'dismissals' => $customer->dismissals,
        ];
    }
}
