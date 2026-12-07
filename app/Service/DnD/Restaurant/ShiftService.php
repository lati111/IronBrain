<?php

namespace App\Service\DnD\Restaurant;

use App\Enum\DnD\Restaurant\WorkStation;
use App\Models\DnD\Restaurant\ActiveBoost;
use App\Models\DnD\Restaurant\Customer;
use App\Models\DnD\Restaurant\Employee;
use App\Models\DnD\Restaurant\Equipment;
use App\Models\DnD\Restaurant\Meal;
use App\Models\DnD\Restaurant\Order;
use App\Models\DnD\Restaurant\OrderItem;
use App\Models\DnD\Restaurant\Restaurant;
use App\Models\DnD\Restaurant\ServiceHistory;
use App\Models\DnD\Restaurant\Table;
use App\Models\DnD\Restaurant\Transaction;
use App\Models\DnD\Restaurant\Work;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Starting and ending services, each of which is logged in the service history */
class ShiftService
{
    public function __construct(
        private readonly OrderService $orderService,
        private readonly GuestlistService $guestlistService,
        private readonly ConsumptionService $consumptionService,
        private readonly KitchenService $kitchenService,
        private readonly WorkService $workService,
    ) {
    }

    /**
     * Starts a service at a time on the restaurant's current date, with a fresh shift total
     * @param Restaurant $restaurant The restaurant
     * @param string $time The time the service starts at, as H:i
     * @return ServiceHistory The log of the service
     * @throws InvalidArgumentException Thrown when a service is already ongoing
     */
    public function startService(Restaurant $restaurant, string $time): ServiceHistory
    {
        if ($restaurant->isInService()) {
            throw new InvalidArgumentException('A service is already ongoing');
        }

        return DB::transaction(function () use ($restaurant, $time) {
            $restaurant->current_time = $time;
            $restaurant->shift_total = 0;
            $restaurant->save();

            $service = new ServiceHistory();
            $service->restaurant_uuid = $restaurant->uuid;
            $service->started_at = $restaurant->getNow();
            $service->profit = 0;
            $service->save();
            $this->guestlistService->resetArrivals($restaurant);
            $this->guestlistService->admitArrivals($restaurant);

            return $service;
        });
    }

    /**
     * Summarises the ongoing service: what has been sold, and the profit so far
     * @param Restaurant $restaurant The restaurant
     * @return array The summary, with the items sold grouped by name
     */
    public function getSummary(Restaurant $restaurant): array
    {
        $service = $restaurant->getCurrentService();

        $items = [];
        if ($service !== null) {
            $items = OrderItem::query()
                ->join(Order::TABLE_NAME, Order::TABLE_NAME . '.uuid', '=', OrderItem::TABLE_NAME . '.order_uuid')
                ->where(Order::TABLE_NAME . '.service_uuid', $service->uuid)
                ->where(Order::TABLE_NAME . '.status', '!=', Order::STATUS_CANCELLED)
                ->groupBy(OrderItem::TABLE_NAME . '.name')
                ->orderBy(OrderItem::TABLE_NAME . '.name')
                ->selectRaw(OrderItem::TABLE_NAME . '.name, COUNT(*) as amount, SUM(' . OrderItem::TABLE_NAME . '.price) as total')
                ->get()
                ->map(fn ($row) => [
                    'name' => $row->name,
                    'amount' => (int) $row->amount,
                    'total' => round((float) $row->total, 2),
                ])->all();
        }

        return [
            'started_at' => $service?->started_at->format('H:i') ?? substr($restaurant->opening_time, 0, 5),
            'time' => $restaurant->getNow()->format('H:i'),
            'items' => $items,
            'profit' => $restaurant->shift_total,
        ];
    }

    /**
     * Ends the ongoing service. Orders that are still going are finished and paid for, after which the profit is
     * added to the restaurant's money and logged in the service history. The kitchen is cleared of meals and prep, all
     * dirty equipment is cleaned, the customers leave, the employees stop working, the guestlist is cleared, and the
     * restaurant's current time is cleared
     * @param Restaurant $restaurant The restaurant
     * @return array The summary of the service, as given by getSummary
     * @throws InvalidArgumentException Thrown when no service is ongoing
     */
    public function endService(Restaurant $restaurant): array
    {
        if (!$restaurant->isInService()) {
            throw new InvalidArgumentException('No service is ongoing');
        }

        return DB::transaction(function () use ($restaurant) {
            $this->finishOrders($restaurant);
            $this->consumptionService->clearTables($restaurant);
            // Whoever is still there leaves, so the tables and the entrance are empty for the next day
            Customer::where('restaurant_uuid', $restaurant->uuid)->update(['visit' => null, 'table_uuid' => null, 'seat' => null, 'table_group' => null, 'entered_at' => null]);
            $summary = $this->getSummary($restaurant);
            $now = $restaurant->getNow();

            // Services started before they were logged get a log from the opening time
            $service = $restaurant->getCurrentService();
            if ($service === null) {
                $service = new ServiceHistory();
                $service->restaurant_uuid = $restaurant->uuid;
                $service->started_at = Carbon::parse($restaurant->date->format('Y-m-d') . ' ' . $restaurant->opening_time);
            }

            $service->ended_at = $now;
            $service->profit = $restaurant->shift_total;
            $service->save();

            // The profit is paid into the restaurant, which is logged as the day's finances
            $transaction = new Transaction();
            $transaction->restaurant_uuid = $restaurant->uuid;
            $transaction->type = Transaction::TYPE_SERVICE;
            $transaction->title = 'Daily finances';
            $transaction->amount = $restaurant->shift_total;
            $transaction->service_uuid = $service->uuid;
            $transaction->occurred_at = $now;
            $transaction->save();

            $this->clearKitchen($restaurant);

            // Everything is washed up after closing, which takes no time off the clock as the service is over
            Equipment::where('restaurant_uuid', $restaurant->uuid)->update(['amount_dirty' => 0]);
            Work::where('restaurant_uuid', $restaurant->uuid)
                ->whereIn('station', [WorkStation::CLEANING->value, WorkStation::TABLE_CLEANING->value, WorkStation::WAITING->value])
                ->delete();
            Table::where('restaurant_uuid', $restaurant->uuid)->update(['clean_bonus' => null]);

            // Boosts last for the service they were activated in
            ActiveBoost::where('restaurant_uuid', $restaurant->uuid)->delete();

            // The staff goes home
            Employee::where('restaurant_uuid', $restaurant->uuid)->update(['stations' => null]);
            Table::where('restaurant_uuid', $restaurant->uuid)->update(['employee_uuid' => null]);

            $restaurant->addMoney($restaurant->shift_total);
            $restaurant->shift_total = 0;
            $restaurant->current_time = null;
            $restaurant->save();

            return $summary;
        });
    }

    /**
     * Clears the kitchen for the next day: queued conversions are cancelled and the rest of the prep queue is dropped,
     * and every meal is thrown away, which gives back the ingredients of those not prepped yet and washes the equipment
     * the others hold
     * @param Restaurant $restaurant The restaurant
     */
    private function clearKitchen(Restaurant $restaurant): void
    {
        $conversions = Work::where('restaurant_uuid', $restaurant->uuid)->where('station', WorkStation::PREP->value)
            ->whereNotNull('output_uuid')->whereColumn('progress', '<', 'work')->get();
        foreach ($conversions as $conversion) {
            $this->workService->cancelConversion($restaurant, $conversion);
        }
        Work::where('restaurant_uuid', $restaurant->uuid)->where('station', WorkStation::PREP->value)->delete();

        foreach (Meal::where('restaurant_uuid', $restaurant->uuid)->get() as $meal) {
            $this->kitchenService->cancelMeal($restaurant, $meal);
        }
    }

    /**
     * Finishes the orders that are still being served or eaten, as their customers pay and leave
     * @param Restaurant $restaurant The restaurant
     */
    private function finishOrders(Restaurant $restaurant): void
    {
        $orders = Order::where('restaurant_uuid', $restaurant->uuid)->whereIn('status', Order::ACTIVE_STATUSES)->get();
        foreach ($orders as $order) {
            $this->orderService->finishOrder($restaurant, $order);
        }
    }
}
