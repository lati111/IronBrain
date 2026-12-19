<?php
namespace App\Http\Api\Modules\DnD\Restaurant;

use App\Enum\ErrorEnum;
use App\Http\Api\AbstractApi;
use App\Http\Api\Modules\DnD\Restaurant\Traits\ResolvesRestaurant;
use App\Models\DnD\Restaurant\Ingredient;
use App\Models\DnD\Restaurant\SupplyOrder;
use App\Service\DnD\Restaurant\SupplyOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

class SupplyOrderApi extends AbstractApi
{
    use ResolvesRestaurant;

    public function __construct(private readonly SupplyOrderService $supplyOrderService)
    {
    }

    /**
     * Lists the restaurant's supply orders
     * @param string $restaurant_uuid The uuid of the restaurant
     * @return JsonResponse The supply orders in JSON format
     */
    public function getOrders(string $restaurant_uuid): JsonResponse
    {
        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->respond(Response::HTTP_NOT_FOUND, 'Restaurant not found');
        }

        return $this->respond(Response::HTTP_OK, 'Supply orders retrieved', [
            'orders' => $this->supplyOrderService->getOrders($restaurant),
            'ingredients' => $this->supplyOrderService->getIngredients($restaurant),
        ]);
    }

    /**
     * Sets up a supply order that is delivered on the same day every month
     * @param Request $request The request parameters as given by Laravel
     * @param string $restaurant_uuid The uuid of the restaurant
     * @return JsonResponse The uuid of the supply order and the updated supply orders in JSON format
     */
    public function createOrder(Request $request, string $restaurant_uuid): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'name'                    => 'required|string|max:255',
            'day'                     => 'required|integer|min:1|max:31',
            // In bits
            'cost'                    => 'required|integer|min:1|max:99999999',
            'items'                   => 'required|array|min:1',
            'items.*.ingredient_uuid' => ['required', 'uuid', Rule::exists(Ingredient::TABLE_NAME, 'uuid')->where('restaurant_uuid', $restaurant_uuid)],
            'items.*.amount'          => 'required|numeric|min:0.01|max:99999',
            // Pays for it and delivers it today as well
            'deliver_now'             => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return $this->respond(Response::HTTP_BAD_REQUEST, ErrorEnum::VALIDATION_FAIL, $validator->errors());
        }

        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->respond(Response::HTTP_NOT_FOUND, 'Restaurant not found');
        }

        try {
            $order = $this->supplyOrderService->createOrder($restaurant, trim($request->get('name')),
                (int) $request->get('day'), (int) $request->get('cost'), $request->get('items'), $request->boolean('deliver_now'));
        } catch (InvalidArgumentException $exception) {
            return $this->respond(Response::HTTP_BAD_REQUEST, $exception->getMessage());
        }

        return $this->respond(Response::HTTP_CREATED, 'Supply order added', [
            'uuid' => $order->uuid,
            'orders' => $this->supplyOrderService->getOrders($restaurant),
        ]);
    }

    /**
     * Cancels a supply order, so it is not delivered again
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $order_uuid The uuid of the supply order
     * @return JsonResponse The updated supply orders in JSON format
     */
    public function deleteOrder(string $restaurant_uuid, string $order_uuid): JsonResponse
    {
        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->respond(Response::HTTP_NOT_FOUND, 'Restaurant not found');
        }

        $order = SupplyOrder::where('uuid', $order_uuid)->where('restaurant_uuid', $restaurant->uuid)->first();
        if ($order === null) {
            return $this->respond(Response::HTTP_NOT_FOUND, 'Supply order not found');
        }

        $order->delete();

        return $this->respond(Response::HTTP_OK, 'Supply order cancelled', [
            'orders' => $this->supplyOrderService->getOrders($restaurant),
        ]);
    }
}
