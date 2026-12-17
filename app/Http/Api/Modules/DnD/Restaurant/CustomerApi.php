<?php
namespace App\Http\Api\Modules\DnD\Restaurant;

use App\Http\Api\Modules\DnD\Restaurant\Traits\GuardsPlayers;
use App\Http\Api\Modules\DnD\Restaurant\Traits\ResolvesRestaurant;
use App\Models\DnD\Restaurant\Customer;
use App\Models\DnD\Restaurant\Employee;
use App\Models\DnD\Restaurant\GuestGroup;
use App\Models\DnD\Restaurant\Table;
use App\Service\DnD\Restaurant\FloorService;
use App\Service\DnD\Restaurant\GuestlistService;
use App\Service\DnD\Restaurant\VisitService;
use App\Service\DnD\Restaurant\WorkService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The restaurant's customers, and the seats at the tables they are seated on
 */
class CustomerApi extends AbstractFloorApi
{
    use ResolvesRestaurant, GuardsPlayers;

    public function __construct(FloorService $floorService, private readonly WorkService $workService, private readonly GuestlistService $guestlistService, private readonly VisitService $visitService)
    {
        parent::__construct($floorService);
    }

    /**
     * Creates a new customer for the restaurant
     * @param Request $request The request parameters as given by Laravel
     * @param string $restaurant_uuid The uuid of the restaurant
     * @return JsonResponse The uuid of the customer and the updated floor state in JSON format
     */
    public function createCustomer(Request $request, string $restaurant_uuid): JsonResponse
    {
        $invalid = $this->validateRequest($request, [
            'name'        => 'required|string|max:64',
            'description' => 'nullable|string',
            // Whether they walk in straight away, waiting at the entrance to be seated
            'at_entrance' => 'nullable|boolean',
        ] + self::CUSTOMER_RULES);
        if ($invalid !== null) {
            return $invalid;
        }

        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->notFound('Restaurant');
        }

        $customer = new Customer();
        $customer->restaurant_uuid = $restaurant->uuid;
        $customer->name            = $request->get('name');
        $customer->description     = $request->get('description');
        $customer->entered_at      = $request->boolean('at_entrance') ? $restaurant->getNow() : null;
        $this->fillCustomer($customer, $request);
        $customer->save();

        return $this->respondWithFloor(Response::HTTP_CREATED, 'Customer created', $restaurant, ['uuid' => $customer->uuid]);
    }

    /**
     * Sends a group from the guestlist to the entrance, where its guests wait as customers to be seated
     * @param Request $request The request parameters as given by Laravel
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $group_uuid The uuid of the group
     * @return JsonResponse The updated floor state in JSON format
     */
    public function addGuestGroup(Request $request, string $restaurant_uuid, string $group_uuid): JsonResponse
    {
        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->notFound('Restaurant');
        }

        $group = $this->findInRestaurant(GuestGroup::class, $restaurant, $group_uuid);
        if ($group === null) {
            return $this->notFound('Group');
        }

        $arrived = $this->guestlistService->addGroup($restaurant, $group);

        return $this->respondWithFloor(Response::HTTP_OK, 'Group arrived with ' . $arrived . ' guests', $restaurant);
    }

    /**
     * Sets the exact time a group on the guestlist arrives at, on the restaurant's current day
     * @param Request $request The request parameters as given by Laravel
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $group_uuid The uuid of the group
     * @return JsonResponse The updated floor state in JSON format
     */
    public function setGuestGroupArrival(Request $request, string $restaurant_uuid, string $group_uuid): JsonResponse
    {
        $invalid = $this->validateRequest($request, [
            'arrives_at' => 'required|date_format:H:i',
        ]);
        if ($invalid !== null) {
            return $invalid;
        }

        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->notFound('Restaurant');
        }

        $group = $this->findInRestaurant(GuestGroup::class, $restaurant, $group_uuid);
        if ($group === null) {
            return $this->notFound('Group');
        }

        if ($group->added_at !== null) {
            return $this->respond(Response::HTTP_UNPROCESSABLE_ENTITY, 'Group has already arrived');
        }

        $now = $restaurant->getNow();
        $arrivesAt = Carbon::parse($now->format('Y-m-d') . ' ' . $request->get('arrives_at'));
        if ($arrivesAt->lte($now)) {
            return $this->respond(Response::HTTP_UNPROCESSABLE_ENTITY, 'Arrival time has already passed');
        }

        $group->arrives_at = $arrivesAt;
        $group->save();

        return $this->respondWithFloor(Response::HTTP_OK, 'Arrival time updated', $restaurant);
    }

    /**
     * Strikes a group from the guestlist before it arrives, so its guests never come
     * @param Request $request The request parameters as given by Laravel
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $group_uuid The uuid of the group
     * @return JsonResponse The updated floor state in JSON format
     */
    public function strikeGuestGroup(Request $request, string $restaurant_uuid, string $group_uuid): JsonResponse
    {
        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->notFound('Restaurant');
        }

        $group = $this->findInRestaurant(GuestGroup::class, $restaurant, $group_uuid);
        if ($group === null) {
            return $this->notFound('Group');
        }

        if ($group->added_at !== null) {
            return $this->respond(Response::HTTP_UNPROCESSABLE_ENTITY, 'Group has already arrived');
        }

        $this->guestlistService->strikeGroup($group);

        return $this->respondWithFloor(Response::HTTP_OK, 'Group struck from the guestlist', $restaurant);
    }

    /**
     * Updates an existing customer. Any field that is left out keeps its current value
     * @param Request $request The request parameters as given by Laravel
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $customer_uuid The uuid of the customer
     * @return JsonResponse The updated floor state in JSON format
     */
    public function editCustomer(Request $request, string $restaurant_uuid, string $customer_uuid): JsonResponse
    {
        $invalid = $this->validateRequest($request, [
            'name'        => 'nullable|string|max:64',
            'description' => 'nullable|string',
        ] + self::CUSTOMER_RULES);
        if ($invalid !== null) {
            return $invalid;
        }

        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->notFound('Restaurant');
        }

        $customer = $this->findInRestaurant(Customer::class, $restaurant, $customer_uuid);
        if ($customer === null) {
            return $this->notFound('Customer');
        }

        $customer->name        = $request->get('name', $customer->name);
        $customer->description = $request->has('description') ? $request->get('description') : $customer->description;
        $this->fillCustomer($customer, $request);
        $customer->save();

        $message = match (true) {
            !$request->has('revealed') || $request->has('name') => 'Customer updated',
            $customer->revealed => $customer->name . ' is revealed',
            default => $customer->name . ' is hidden as ' . ($customer->hidden_name ?: Customer::UNKNOWN_NAME),
        };
        return $this->respondWithFloor(Response::HTTP_OK, $message, $restaurant);
    }

    /**
     * Sets the description of a customer, which players write down for the customers they get to know. Customers from
     * a random guest are temporary, so there is nothing to keep it for
     * @param Request $request The request parameters as given by Laravel
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $customer_uuid The uuid of the customer
     * @return JsonResponse The updated floor state in JSON format
     */
    public function describeCustomer(Request $request, string $restaurant_uuid, string $customer_uuid): JsonResponse
    {
        $invalid = $this->validateRequest($request, [
            'description' => 'nullable|string|max:2000',
        ]);
        if ($invalid !== null) {
            return $invalid;
        }

        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->notFound('Restaurant');
        }

        $customer = $this->findInRestaurant(Customer::class, $restaurant, $customer_uuid);
        if ($customer === null) {
            return $this->notFound('Customer');
        }

        if ($customer->guest_uuid !== null) {
            return $this->respond(Response::HTTP_UNPROCESSABLE_ENTITY, 'Temporary customers can not be described');
        }

        $customer->description = $request->get('description');
        $customer->save();

        return $this->respondWithFloor(Response::HTTP_OK, 'Description saved', $restaurant);
    }

    /** @var array The rules for the hidden name, whether it is revealed, how the customer tips, and how fast they eat */
    private const array CUSTOMER_RULES = [
        'hidden_name'     => 'nullable|string|max:64',
        'revealed'        => 'nullable|boolean',
        'tip_expectation' => 'nullable|integer|min:1|max:5',
        'tip_rate'        => 'nullable|numeric|min:0|max:10000',
        'tip_cap'         => 'nullable|numeric|min:0|max:99999999',
        'eating_speed'    => 'nullable|numeric|min:0.1|max:100',
    ];

    /**
     * Sets the hidden name, whether it is revealed, and how the customer tips and how fast they eat, from the fields
     * that are given. A hidden name that is left empty goes back to none
     */
    private function fillCustomer(Customer $customer, Request $request): void
    {
        if ($request->has('hidden_name')) {
            $customer->hidden_name = $request->filled('hidden_name') ? trim($request->get('hidden_name')) : null;
        }
        if ($request->has('revealed')) {
            $customer->revealed = $request->boolean('revealed');
        }
        if ($request->filled('tip_expectation')) {
            $customer->tip_expectation = (int) $request->get('tip_expectation');
        }
        if ($request->filled('tip_rate')) {
            $customer->tip_rate = round((float) $request->get('tip_rate'), 2);
        }
        if ($request->filled('tip_cap')) {
            $customer->tip_cap = round((float) $request->get('tip_cap'), 2);
        }
        if ($request->filled('eating_speed')) {
            $customer->eating_speed = round((float) $request->get('eating_speed'), 2);
        }
    }

    /**
     * Seats a customer on a seat of a table, or unseats them when no table is given. Unseating does not delete them
     * @param Request $request The request parameters as given by Laravel
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $customer_uuid The uuid of the customer
     * @return JsonResponse The updated floor state in JSON format
     */
    public function seatCustomer(Request $request, string $restaurant_uuid, string $customer_uuid): JsonResponse
    {
        $invalid = $this->validateRequest($request, [
            'table_uuid'  => 'nullable|string|max:255',
            'seat'        => 'required_with:table_uuid|nullable|integer|min:1',
            // Whether a customer who is unseated goes back to the entrance, rather than off the floor
            'to_entrance' => 'nullable|boolean',
            // The group of the table they sit with, which is the first one there by default
            'group'       => 'nullable|integer|min:1',
        ]);
        if ($invalid !== null) {
            return $invalid;
        }

        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->notFound('Restaurant');
        }

        $customer = $this->findInRestaurant(Customer::class, $restaurant, $customer_uuid);
        if ($customer === null) {
            return $this->notFound('Customer');
        }

        $tableUuid = $request->get('table_uuid');
        $table = $tableUuid !== null ? $this->findInRestaurant(Table::class, $restaurant, $tableUuid) : null;
        if ($tableUuid !== null && $table === null) {
            return $this->notFound('Table');
        }

        // Players bring customers from the entrance to the tables their employees wait, and nowhere else
        if ($restaurant->isPlayer(Auth::user())) {
            if ($table === null || $customer->table_uuid !== null) {
                return $this->respond(Response::HTTP_FORBIDDEN, 'Players only seat customers waiting at the entrance');
            }

            $denied = $this->denyPlayerUnlessWaiting($restaurant, $table);
            if ($denied !== null) {
                return $denied;
            }
        }

        try {
            $seat = $request->get('seat');
            $group = $request->filled('group') ? (int) $request->get('group') : null;

            // During service, a table's waiter takes the customer there, which takes them a while
            $waiter = $table?->employee_uuid !== null && $restaurant->isInService() ? Employee::find($table->employee_uuid) : null;
            if ($waiter !== null) {
                $this->workService->queueSeating($restaurant, $customer, $table, (int) $seat, $group);
                // Players can't move the clock themselves, so the time passes until they are seated
                if ($restaurant->isPlayer(Auth::user())) {
                    $this->visitService->advanceUntilSeated($restaurant, $table->uuid);
                }
                return $this->respondWithFloor(Response::HTTP_OK, sprintf('%s is seating %s', $waiter->name, $customer->getShownName()), $restaurant);
            }

            $this->floorService->seatCustomer($customer, $table, $seat !== null ? (int) $seat : null,
                $request->boolean('to_entrance') ? $restaurant->getNow() : null, $restaurant->getNow(), $group);
        } catch (InvalidArgumentException $exception) {
            return $this->respond(Response::HTTP_BAD_REQUEST, $exception->getMessage());
        }

        return $this->respondWithFloor(Response::HTTP_OK, $table !== null ? 'Customer seated' : 'Customer unseated', $restaurant);
    }

    /**
     * Seats the party of a group, everyone of it waiting at the entrance, on free seats of a table in one go
     * @param Request $request The request parameters as given by Laravel
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $group_uuid The uuid of the group the party arrived as
     * @return JsonResponse The updated floor state in JSON format
     */
    public function seatParty(Request $request, string $restaurant_uuid, string $group_uuid): JsonResponse
    {
        $invalid = $this->validateRequest($request, [
            'table_uuid' => 'required|string|max:255',
            // The group of the table each customer of the party sits with, by customer uuid
            'groups'     => 'nullable|array',
            'groups.*'   => 'integer|min:1',
        ]);
        if ($invalid !== null) {
            return $invalid;
        }

        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->notFound('Restaurant');
        }

        $group = $this->findInRestaurant(GuestGroup::class, $restaurant, $group_uuid);
        if ($group === null) {
            return $this->notFound('Group');
        }

        $table = $this->findInRestaurant(Table::class, $restaurant, $request->get('table_uuid'));
        if ($table === null) {
            return $this->notFound('Table');
        }

        // Players bring parties from the entrance to the tables their employees wait
        if ($restaurant->isPlayer(Auth::user())) {
            $denied = $this->denyPlayerUnlessWaiting($restaurant, $table);
            if ($denied !== null) {
                return $denied;
            }
        }

        $party = Customer::where('restaurant_uuid', $restaurant->uuid)->where('guest_group_uuid', $group->uuid)
            ->whereNull('table_uuid')->whereNotNull('entered_at')->orderBy('entered_at')->get();
        if ($party->isEmpty()) {
            return $this->respond(Response::HTTP_BAD_REQUEST, 'Nobody of that party is at the entrance');
        }

        $seats = $this->floorService->getFreeSeats($table, $party->pluck('uuid')->all());
        if (count($seats) < $party->count()) {
            return $this->respond(Response::HTTP_BAD_REQUEST, sprintf('%s has no room for a party of %d', $table->name, $party->count()));
        }

        // During service, a table's waiter takes each of them there, which takes them a while
        $waiter = $table->employee_uuid !== null && $restaurant->isInService() ? Employee::find($table->employee_uuid) : null;
        $groups = $request->get('groups', []);
        try {
            DB::transaction(function () use ($restaurant, $party, $table, $seats, $waiter, $groups) {
                foreach ($party->values() as $index => $customer) {
                    $partyGroup = isset($groups[$customer->uuid]) ? (int) $groups[$customer->uuid] : null;
                    if ($waiter !== null) {
                        $this->workService->queueSeating($restaurant, $customer, $table, $seats[$index], $partyGroup);
                        continue;
                    }

                    $this->floorService->seatCustomer($customer, $table, $seats[$index], null, $restaurant->getNow(), $partyGroup);
                }
            });
        } catch (InvalidArgumentException $exception) {
            return $this->respond(Response::HTTP_BAD_REQUEST, $exception->getMessage());
        }

        if ($waiter !== null && $restaurant->isPlayer(Auth::user())) {
            $this->visitService->advanceUntilSeated($restaurant, $table->uuid);
        }

        $message = $waiter !== null ? sprintf('%s is seating a party of %d', $waiter->name, $party->count()) : 'Party seated';
        return $this->respondWithFloor(Response::HTTP_OK, $message, $restaurant);
    }

    /**
     * Brings a customer who isn't seated to the entrance to wait there, or sends them off the floor
     * @param Request $request The request parameters as given by Laravel
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $customer_uuid The uuid of the customer
     * @return JsonResponse The updated floor state in JSON format
     */
    public function moveToEntrance(Request $request, string $restaurant_uuid, string $customer_uuid): JsonResponse
    {
        $invalid = $this->validateRequest($request, [
            'at_entrance' => 'required|boolean',
        ]);
        if ($invalid !== null) {
            return $invalid;
        }

        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->notFound('Restaurant');
        }

        $customer = $this->findInRestaurant(Customer::class, $restaurant, $customer_uuid);
        if ($customer === null) {
            return $this->notFound('Customer');
        }

        $atEntrance = $request->boolean('at_entrance');
        try {
            $this->floorService->setAtEntrance($customer, $atEntrance ? $restaurant->getNow() : null);
        } catch (InvalidArgumentException $exception) {
            return $this->respond(Response::HTTP_BAD_REQUEST, $exception->getMessage());
        }

        return $this->respondWithFloor(Response::HTTP_OK, $atEntrance ? $customer->getShownName() . ' is at the entrance' : $customer->getShownName() . ' left', $restaurant);
    }

    /**
     * Sends off the customers of a seated customer's group who were picked, leaving the rest of the group seated
     * @param Request $request The request parameters as given by Laravel
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $customer_uuid The uuid of a customer of the group
     * @return JsonResponse The updated floor state in JSON format
     */
    public function sendOffGroup(Request $request, string $restaurant_uuid, string $customer_uuid): JsonResponse
    {
        $invalid = $this->validateRequest($request, [
            // The customers of the group that leave, where none keeps everyone seated
            'uuids'   => 'nullable|array',
            'uuids.*' => 'string|max:255',
        ]);
        if ($invalid !== null) {
            return $invalid;
        }

        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->notFound('Restaurant');
        }

        $customer = $this->findInRestaurant(Customer::class, $restaurant, $customer_uuid);
        if ($customer === null) {
            return $this->notFound('Customer');
        }
        if ($customer->table_uuid === null) {
            return $this->respond(Response::HTTP_BAD_REQUEST, 'Customer is not seated');
        }

        $this->visitService->sendOff($restaurant, $customer, $request->get('uuids', []));

        return $this->respondWithFloor(Response::HTTP_OK, 'Group updated', $restaurant);
    }

    /**
     * Dismisses the picked seated customers, who leave unsatisfied with the portions they were served
     * @param Request $request The request parameters as given by Laravel
     * @param string $restaurant_uuid The uuid of the restaurant
     * @return JsonResponse The updated floor state in JSON format
     */
    public function dismissCustomers(Request $request, string $restaurant_uuid): JsonResponse
    {
        $invalid = $this->validateRequest($request, [
            'uuids'   => 'required|array|min:1',
            'uuids.*' => 'string|max:255',
        ]);
        if ($invalid !== null) {
            return $invalid;
        }

        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->notFound('Restaurant');
        }

        $customers = Customer::where('restaurant_uuid', $restaurant->uuid)->whereIn('uuid', $request->get('uuids'))->whereNotNull('table_uuid')->get();
        if ($customers->count() !== count(array_unique($request->get('uuids')))) {
            return $this->respond(Response::HTTP_BAD_REQUEST, 'Only seated customers can be dismissed');
        }

        DB::transaction(fn () => $this->visitService->dismiss($restaurant, $customers));

        return $this->respondWithFloor(Response::HTTP_OK, 'Customers dismissed', $restaurant);
    }

    /**
     * Changes when the group of a seated customer plans to leave, and whether they stay on for another meal
     * @param Request $request The request parameters as given by Laravel
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $customer_uuid The uuid of a customer of the group
     * @return JsonResponse The updated floor state in JSON format
     */
    public function editVisit(Request $request, string $restaurant_uuid, string $customer_uuid): JsonResponse
    {
        $invalid = $this->validateRequest($request, [
            // Leaving either out keeps it as it is
            'ends_at' => 'nullable|date_format:H:i',
            'extends' => 'nullable|boolean',
        ]);
        if ($invalid !== null) {
            return $invalid;
        }

        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->notFound('Restaurant');
        }

        $customer = $this->findInRestaurant(Customer::class, $restaurant, $customer_uuid);
        if ($customer === null) {
            return $this->notFound('Customer');
        }
        if ($customer->table_uuid === null) {
            return $this->respond(Response::HTTP_BAD_REQUEST, 'Customer is not seated');
        }

        $this->visitService->editVisit($restaurant, $customer, $request->get('ends_at'), $request->filled('extends') ? $request->boolean('extends') : null);

        return $this->respondWithFloor(Response::HTTP_OK, 'Visit updated', $restaurant);
    }

    /**
     * Deletes a customer
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $customer_uuid The uuid of the customer
     * @return JsonResponse The updated floor state in JSON format
     */
    public function deleteCustomer(string $restaurant_uuid, string $customer_uuid): JsonResponse
    {
        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->notFound('Restaurant');
        }

        $customer = $this->findInRestaurant(Customer::class, $restaurant, $customer_uuid);
        if ($customer === null) {
            return $this->notFound('Customer');
        }

        $customer->delete();

        return $this->respondWithFloor(Response::HTTP_OK, 'Customer deleted', $restaurant);
    }
}
