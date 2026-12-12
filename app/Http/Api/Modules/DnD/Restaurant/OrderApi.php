<?php
namespace App\Http\Api\Modules\DnD\Restaurant;

use App\Http\Api\Modules\DnD\Restaurant\Traits\ResolvesRestaurant;
use App\Models\DnD\Restaurant\Customer;
use App\Models\DnD\Restaurant\Order;
use App\Models\DnD\Restaurant\Recipe;
use App\Models\DnD\Restaurant\Restaurant;
use App\Models\DnD\Restaurant\ServedMeal;
use App\Models\DnD\Restaurant\Table;
use App\Service\DnD\Restaurant\AutoOrderService;
use App\Service\DnD\Restaurant\OrderService;
use App\Service\DnD\Restaurant\ServiceStateService;
use App\Service\DnD\Restaurant\VisitService;
use App\Service\DnD\Restaurant\WorkQueueService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The orders at the tables during service: placing and editing them, bringing plated portions to them, the portions
 * being eaten, and finishing or cancelling them
 */
class OrderApi extends AbstractServiceApi
{
    use ResolvesRestaurant;

    public function __construct(
        ServiceStateService $serviceStateService,
        private readonly OrderService $orderService,
        private readonly AutoOrderService $autoOrderService,
        private readonly VisitService $visitService,
        private readonly WorkQueueService $workQueueService,
    ) {
        parent::__construct($serviceStateService);
    }

    //| Placing & editing

    /**
     * Places an order at a table. Without items, the table's waiter goes to take the order, after which what was
     * ordered is noted down by editing it. Sent as JSON, any items each being a portion: a recipe, and the one customer
     * it is for, or none when it is for the table
     * @param Request $request The request parameters as given by Laravel
     * @param string $restaurant_uuid The uuid of the restaurant
     * @return JsonResponse The updated service state in JSON format
     */
    public function placeOrder(Request $request, string $restaurant_uuid): JsonResponse
    {
        $invalid = $this->validateRequest($request, [
            'table_uuid'            => 'required|string|max:255',
            // The group of the table ordering, which is the first one there by default
            'group'                 => 'nullable|integer|min:1',
            'items'                 => 'nullable|array|max:200',
            'items.*.recipe_uuid'   => 'required|string|max:255',
            'items.*.customer_uuid' => 'nullable|string|max:255',
            'wait_offset'           => 'nullable|integer|min:0|max:1440',
        ]);
        if ($invalid !== null) {
            return $invalid;
        }

        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->notFound('Restaurant');
        }

        $table = $this->findInRestaurant(Table::class, $restaurant, $request->get('table_uuid'));
        if ($table === null) {
            return $this->notFound('Table');
        }

        // Players send the waiter of their table to take an order, and note it down once taken
        $denied = $this->denyPlayerUnlessWaiting($restaurant, $table);
        if ($denied !== null) {
            return $denied;
        }

        $items = $this->resolveOrderItems($restaurant, null, $request->get('items') ?? []);
        if ($items instanceof JsonResponse) {
            return $items;
        }

        $message = $items === [] ? 'Taking the order' : 'Order placed';
        $waitOffset = $request->get('wait_offset') !== null ? (int) $request->get('wait_offset') : null;
        $group = $request->get('group') !== null ? (int) $request->get('group') : null;
        return $this->attempt($restaurant, $message, fn () => $this->orderService->placeOrder($restaurant, $table, $items, $waitOffset, $group), Response::HTTP_CREATED);
    }

    /**
     * Edits the items of an order. Sent as JSON, with every item the order should have: existing ones by their uuid,
     * and new ones by their recipe, each with the one customer it is for. Unserved items that are left out are removed
     * @param Request $request The request parameters as given by Laravel
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $order_uuid The uuid of the order
     * @return JsonResponse The updated service state in JSON format
     */
    public function editOrder(Request $request, string $restaurant_uuid, string $order_uuid): JsonResponse
    {
        $invalid = $this->validateRequest($request, [
            'items'                 => 'required|array|min:1|max:200',
            'items.*.uuid'          => 'nullable|string|max:255',
            'items.*.recipe_uuid'   => 'required_without:items.*.uuid|nullable|string|max:255',
            'items.*.customer_uuid' => 'nullable|string|max:255',
            'wait_offset'           => 'nullable|integer|min:0|max:1440',
        ]);
        if ($invalid !== null) {
            return $invalid;
        }

        return $this->withOrder($restaurant_uuid, $order_uuid, function (Restaurant $restaurant, Order $order) use ($request) {
            $denied = $this->denyPlayerUnlessTaking($restaurant, $order);
            if ($denied !== null) {
                return $denied;
            }

            $items = $this->resolveOrderItems($restaurant, $order, $request->get('items'));
            if ($items instanceof JsonResponse) {
                return $items;
            }

            $waitOffset = $request->get('wait_offset') !== null ? (int) $request->get('wait_offset') : null;
            return $this->attempt($restaurant, 'Order updated', fn () => $this->orderService->editOrder($restaurant, $order, $items, $waitOffset));
        });
    }

    /**
     * Settles a part of a customer's auto-order that was left to the one taking the order: the recipe picked for it, or
     * none when it can't be accepted, which takes it off the order
     * @param Request $request The request parameters as given by Laravel
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $order_uuid The uuid of the order
     * @return JsonResponse The updated service state in JSON format
     */
    public function settleAutoOrder(Request $request, string $restaurant_uuid, string $order_uuid): JsonResponse
    {
        $invalid = $this->validateRequest($request, [
            'customer_uuid' => 'required|string|max:255',
            'index'         => 'required|integer|min:0',
            'recipe_uuid'   => 'nullable|string|max:255',
        ]);
        if ($invalid !== null) {
            return $invalid;
        }

        return $this->withOrder($restaurant_uuid, $order_uuid, function (Restaurant $restaurant, Order $order) use ($request) {
            $denied = $this->denyPlayerUnlessTaking($restaurant, $order);
            if ($denied !== null) {
                return $denied;
            }

            $customer = $this->findInRestaurant(Customer::class, $restaurant, $request->get('customer_uuid'));
            if ($customer === null) {
                return $this->notFound('Customer');
            }

            $recipe = null;
            if ($request->get('recipe_uuid') !== null) {
                $recipe = $this->findInRestaurant(Recipe::class, $restaurant, $request->get('recipe_uuid'));
                if ($recipe === null) {
                    return $this->notFound('Recipe');
                }
            }

            $message = $recipe !== null ? $recipe->name . ' ordered' : 'Taken off the order';
            return $this->attempt($restaurant, $message, fn () => $this->workQueueService->settleAutoOrder($order, $restaurant, $customer, (int) $request->get('index'), $recipe));
        });
    }

    /**
     * Sets the tip and the discount of an order, which change what is paid once it is finished
     * @param Request $request The request parameters as given by Laravel
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $order_uuid The uuid of the order
     * @return JsonResponse The updated service state in JSON format
     */
    public function adjustOrder(Request $request, string $restaurant_uuid, string $order_uuid): JsonResponse
    {
        $invalid = $this->validateRequest($request, [
            'tip'      => 'required|numeric|min:0|max:99999999',
            'discount' => 'required|numeric|min:0|max:99999999',
        ]);
        if ($invalid !== null) {
            return $invalid;
        }

        return $this->withOrder($restaurant_uuid, $order_uuid, fn (Restaurant $restaurant, Order $order) => $this->attempt(
            $restaurant, 'Tip and discount saved',
            fn () => $this->orderService->setTipAndDiscount($order, (float) $request->get('tip'), (float) $request->get('discount'))
        ));
    }

    //| Serving & eating

    /**
     * Brings a plated portion to a table that ordered it
     * @param Request $request The request parameters as given by Laravel
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $plate_uuid The uuid of the plated portion
     * @return JsonResponse The updated service state in JSON format
     */
    public function deliverPlate(Request $request, string $restaurant_uuid, string $plate_uuid): JsonResponse
    {
        $invalid = $this->validateRequest($request, [
            'table_uuid' => 'required|string|max:255',
        ]);
        if ($invalid !== null) {
            return $invalid;
        }

        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->notFound('Restaurant');
        }

        $plate = $this->findInRestaurant(ServedMeal::class, $restaurant, $plate_uuid);
        if ($plate === null) {
            return $this->notFound('Plate');
        }

        $table = $this->findInRestaurant(Table::class, $restaurant, $request->get('table_uuid'));
        if ($table === null) {
            return $this->notFound('Table');
        }

        // Players bring plates to the tables their employees wait
        $denied = $this->denyPlayerUnlessWaiting($restaurant, $table);
        if ($denied !== null) {
            return $denied;
        }

        return $this->attempt($restaurant, 'On its way to ' . $table->name, fn () => $this->orderService->deliverPlate($restaurant, $plate, $table));
    }

    /**
     * Marks every served portion of an order that isn't eaten yet as eaten, returning their serving equipment dirty
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $order_uuid The uuid of the order
     * @return JsonResponse The updated service state in JSON format
     */
    public function consumeOrder(string $restaurant_uuid, string $order_uuid): JsonResponse
    {
        return $this->withOrder($restaurant_uuid, $order_uuid, fn (Restaurant $restaurant, Order $order) => $this->attempt(
            $restaurant, 'Meal consumed', fn () => $this->orderService->consumeOrder($restaurant, $order)
        ));
    }

    /**
     * Marks a single served portion of an order as eaten, returning its serving equipment dirty
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $order_uuid The uuid of the order
     * @param string $item_uuid The uuid of the portion
     * @return JsonResponse The updated service state in JSON format
     */
    public function consumeOrderItem(string $restaurant_uuid, string $order_uuid, string $item_uuid): JsonResponse
    {
        return $this->withOrder($restaurant_uuid, $order_uuid, function (Restaurant $restaurant, Order $order) use ($item_uuid) {
            $item = $order->Items()->where('uuid', $item_uuid)->first();
            if ($item === null) {
                return $this->notFound('Item');
            }

            return $this->attempt($restaurant, $item->name . ' consumed', fn () => $this->orderService->consumeItem($restaurant, $item));
        });
    }

    /**
     * Has the table of an order order again, adding a round to the order that the waiter goes and takes. Players do
     * so for the tables their employees wait
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $order_uuid The uuid of the order
     * @return JsonResponse The updated service state in JSON format
     */
    public function reorder(string $restaurant_uuid, string $order_uuid): JsonResponse
    {
        return $this->withOrder($restaurant_uuid, $order_uuid, function (Restaurant $restaurant, Order $order) {
            $denied = $this->denyPlayerUnlessWaiting($restaurant, $order->Table);
            if ($denied !== null) {
                return $denied;
            }

            return $this->attempt($restaurant, 'Order placed again', fn () => $this->orderService->reorder($restaurant, $order));
        });
    }

    //| Finishing & cancelling

    /**
     * Has the table of an order ask for the bill, after which the wait until it is settled counts against the service
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $order_uuid The uuid of the order
     * @return JsonResponse The updated service state in JSON format
     */
    public function requestBill(string $restaurant_uuid, string $order_uuid): JsonResponse
    {
        return $this->withOrder($restaurant_uuid, $order_uuid, fn (Restaurant $restaurant, Order $order) => $this->attempt(
            $restaurant, 'Bill requested', fn () => $this->orderService->requestBill($restaurant, $order)
        ));
    }

    /**
     * Gets the bill of an order that was settled, so it can be looked at again from the event log
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $order_uuid The uuid of the order
     * @return JsonResponse The bill in JSON format
     */
    public function showBill(string $restaurant_uuid, string $order_uuid): JsonResponse
    {
        return $this->withOrder($restaurant_uuid, $order_uuid, function (Restaurant $restaurant, Order $order) {
            if ($order->status !== Order::STATUS_FINISHED) {
                return $this->respond(Response::HTTP_BAD_REQUEST, 'The bill has not been settled yet');
            }

            $bill = $this->orderService->describeBill($order->load(['Items.Customer', 'Table']), $this->orderService->getCustomerTips($order), $order->paid_at ?? $restaurant->getNow());

            return $this->respond(Response::HTTP_OK, 'Bill retrieved', ['bill' => $bill]);
        });
    }

    /**
     * Has the waiter of a table go and take the bill of an order the table asked for, with the time passing until
     * they are done. Players do so for the tables their employees wait
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $order_uuid The uuid of the order
     * @return JsonResponse The updated service state in JSON format
     */
    public function takeBill(string $restaurant_uuid, string $order_uuid): JsonResponse
    {
        return $this->withOrder($restaurant_uuid, $order_uuid, function (Restaurant $restaurant, Order $order) {
            $denied = $this->denyPlayerUnlessWaiting($restaurant, $order->Table);
            if ($denied !== null) {
                return $denied;
            }

            return $this->attempt($restaurant, 'Bill taken', function () use ($restaurant, $order) {
                $this->orderService->takeBill($restaurant, $order);
                $this->visitService->advanceUntilBilled($restaurant, $order);
            });
        });
    }

    /**
     * Settles the bill the waiter took, which finishes the order and has the customers waiting for it leave. Players do
     * so for the tables their employees wait
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $order_uuid The uuid of the order
     * @return JsonResponse The updated service state, along with the bill of the order, in JSON format
     */
    public function settleBill(string $restaurant_uuid, string $order_uuid): JsonResponse
    {
        return $this->withOrder($restaurant_uuid, $order_uuid, function (Restaurant $restaurant, Order $order) {
            $denied = $this->denyPlayerUnlessWaiting($restaurant, $order->Table);
            if ($denied !== null) {
                return $denied;
            }
            if ($order->bill_taken_at === null) {
                return $this->respond(Response::HTTP_BAD_REQUEST, 'The bill has not been taken yet');
            }

            return $this->finish($restaurant, $order);
        });
    }

    /**
     * Finishes an order, paying it into the shift total
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $order_uuid The uuid of the order
     * @return JsonResponse The updated service state, along with the bill of the order, in JSON format
     */
    public function finishOrder(string $restaurant_uuid, string $order_uuid): JsonResponse
    {
        return $this->withOrder($restaurant_uuid, $order_uuid, fn (Restaurant $restaurant, Order $order) => $this->finish($restaurant, $order));
    }

    /**
     * Cancels an order, so nothing is paid for it
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $order_uuid The uuid of the order
     * @return JsonResponse The updated service state in JSON format
     */
    public function cancelOrder(string $restaurant_uuid, string $order_uuid): JsonResponse
    {
        return $this->withOrder($restaurant_uuid, $order_uuid, function (Restaurant $restaurant, Order $order) {
            $denied = $this->denyPlayerUnlessTaking($restaurant, $order);
            if ($denied !== null) {
                return $denied;
            }

            return $this->attempt($restaurant, 'Order cancelled', fn () => $this->orderService->cancelOrder($restaurant, $order));
        });
    }

    //| Helpers

    /**
     * Turns a player away from an order unless their waiter is still taking it, as placed orders are for managers
     * @param Restaurant $restaurant The restaurant
     * @param Order $order The order
     * @return JsonResponse|null An error response for a player who may not, or null to go ahead
     */
    private function denyPlayerUnlessTaking(Restaurant $restaurant, Order $order): ?JsonResponse
    {
        if (in_array($order->status, [Order::STATUS_TAKING, Order::STATUS_TAKEN], true)) {
            return $this->denyPlayerUnlessWaiting($restaurant, $order->Table);
        }

        return $this->denyPlayerUnless($restaurant, fn () => false, 'Only a manager can change an order that has been placed');
    }

    /**
     * Finishes an order, after which the customers waiting for its bill leave
     * @param Restaurant $restaurant The restaurant
     * @param Order $order The order
     * @return JsonResponse The updated service state, along with the bill of the order, in JSON format
     */
    private function finish(Restaurant $restaurant, Order $order): JsonResponse
    {
        return $this->attempt($restaurant, 'Order finished', function () use ($restaurant, $order) {
            $now = $restaurant->getNow();
            $tips = $this->orderService->finishOrder($restaurant, $order);
            $bill = $this->orderService->describeBill($order->fresh(['Items.Customer', 'Table']), $tips, $now);
            $this->visitService->leaveBilled($restaurant, $order);

            return $this->respond(Response::HTTP_OK, 'Order finished', $this->getState($restaurant->fresh()) + ['bill' => $bill]);
        });
    }

    /**
     * Resolves the restaurant and one of its orders, then responds with what the action gives
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $order_uuid The uuid of the order
     * @param Closure $action The action, given the restaurant and order, returning the response
     * @return JsonResponse The response, or an error, in JSON format
     */
    private function withOrder(string $restaurant_uuid, string $order_uuid, Closure $action): JsonResponse
    {
        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->notFound('Restaurant');
        }

        $order = $this->findInRestaurant(Order::class, $restaurant, $order_uuid);
        if ($order === null) {
            return $this->notFound('Order');
        }

        return $action($restaurant, $order);
    }

    /**
     * Resolves the items given for an order: existing items of the order by their uuid, and new ones by their recipe,
     * each with the customer it is for
     * @param Restaurant $restaurant The restaurant
     * @param Order|null $order The order the existing items belong to, or null when placing a new order
     * @param array $entries The items as sent
     * @return array|JsonResponse The items, each with an item or a recipe and a customer, or an error when one isn't found or
     * an auto-ordered item is given to another customer
     */
    private function resolveOrderItems(Restaurant $restaurant, ?Order $order, array $entries): array|JsonResponse
    {
        $items = [];
        foreach ($entries as $entry) {
            $customer = null;
            if (($entry['customer_uuid'] ?? null) !== null) {
                $customer = $this->findInRestaurant(Customer::class, $restaurant, $entry['customer_uuid']);
                if ($customer === null) {
                    return $this->notFound('Customer');
                }
            }

            if ($order !== null && ($entry['uuid'] ?? null) !== null) {
                $item = $order->Items()->where('uuid', $entry['uuid'])->first();
                if ($item === null) {
                    return $this->notFound('Item');
                }

                // The portions an auto-order was placed with stay with the customer that ordered them
                if ($order->status === Order::STATUS_TAKEN && $item->customer_uuid !== $customer?->uuid) {
                    return $this->respond(Response::HTTP_BAD_REQUEST, 'Auto-ordered items stay with their customer');
                }

                $items[] = ['item' => $item, 'customer' => $customer];
                continue;
            }

            $recipe = $this->findInRestaurant(Recipe::class, $restaurant, $entry['recipe_uuid']);
            if ($recipe === null) {
                return $this->notFound('Recipe');
            }

            $items[] = ['recipe' => $recipe, 'customer' => $customer];
        }

        return $items;
    }
}
