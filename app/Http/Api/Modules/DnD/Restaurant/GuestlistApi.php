<?php
namespace App\Http\Api\Modules\DnD\Restaurant;

use App\Enum\DnD\Restaurant\GuestPhase;
use App\Enum\DnD\Restaurant\OrderMeal;
use App\Http\Api\AbstractApi;
use App\Http\Api\Modules\DnD\Restaurant\Traits\ResolvesRestaurant;
use App\Http\Api\Modules\DnD\Restaurant\Traits\RespondsWithErrors;
use App\Models\DnD\Restaurant\Customer;
use App\Models\DnD\Restaurant\Guest;
use App\Models\DnD\Restaurant\GuestGroup;
use App\Models\DnD\Restaurant\GuestPreset;
use App\Models\DnD\Restaurant\Ingredient;
use App\Models\DnD\Restaurant\Recipe;
use App\Models\DnD\Restaurant\Restaurant;
use App\Service\DnD\Restaurant\AutoOrderService;
use App\Service\DnD\Restaurant\GuestlistFillService;
use App\Service\DnD\Restaurant\GuestlistService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The restaurant's guestlist: the customers and random guests expected on a day, in groups or on their own, and what
 * each of them orders by themselves
 */
class GuestlistApi extends AbstractApi
{
    use RespondsWithErrors, ResolvesRestaurant;

    /** @var array The rules for a budget and the order placed within it */
    private const array ORDER_RULES = [
        'budget'                   => 'nullable|numeric|min:0|max:99999999',
        'kitchen_preference'       => 'nullable|in:ignores,prefers,always',
        'sales_preference'         => 'nullable|in:ignores,mildly,prefers,greatly',
        'menu_preference'          => 'nullable|in:on_menu,ignores',
        'auto_order'               => 'nullable|array|max:20',
        'auto_order.*.recipe_uuid' => 'nullable|string|max:255',
        'auto_order.*.chance'      => 'nullable|integer|min:0|max:100',
        'auto_order.*.meal'        => 'nullable|in:main,lunch,extended',
        'auto_order.*.accepts_substitutes' => 'nullable|boolean',
        'auto_order.*.accepts_variants'    => 'nullable|boolean',
        'auto_order.*.recommendation'      => 'nullable|boolean',
        'auto_order.*.type'        => 'nullable|string|max:64',
        'auto_order.*.categories'            => 'nullable|array|max:20',
        'auto_order.*.categories.*'          => 'string|max:64',
        'auto_order.*.forbidden_categories'   => 'nullable|array|max:20',
        'auto_order.*.forbidden_categories.*' => 'string|max:64',
        'auto_order.*.tags'        => 'nullable|array|max:20',
        'auto_order.*.tags.*'      => 'string|max:64',
        'auto_order.*.forbidden_tags'   => 'nullable|array|max:20',
        'auto_order.*.forbidden_tags.*' => 'string|max:64',
        'auto_order.*.ingredients'            => 'nullable|array|max:20',
        'auto_order.*.ingredients.*'          => 'string|max:64',
        'auto_order.*.forbidden_ingredients'   => 'nullable|array|max:20',
        'auto_order.*.forbidden_ingredients.*' => 'string|max:64',
        'auto_order.*.budget'      => 'nullable|numeric|min:0|max:99999999',
        'meals'                    => 'nullable|array',
        'meals.*.chance'           => 'nullable|integer|min:0|max:100',
        'meals.*.budget'           => 'nullable|numeric|min:0|max:99999999',
        'stay_min'                 => 'nullable|integer|min:1|max:1440',
        'stay_max'                 => 'nullable|integer|min:1|max:1440',
        'extension_min'            => 'nullable|integer|min:1|max:1440',
        'extension_max'            => 'nullable|integer|min:1|max:1440',
        'max_stay'                 => 'nullable|integer|min:1|max:1440',
    ];

    /** @var array The rules for a guest's budget and order, and whether they order at the table instead */
    private const array GUEST_ORDER_RULES = [
        'manual_order' => 'nullable|boolean',
    ] + self::ORDER_RULES;

    /** @var array The rules for a preset's names, tips, budget and order */
    private const array GUEST_RULES = [
        'hidden_name'     => 'nullable|string|max:64',
        'description'     => 'nullable|string',
        'tip_expectation' => 'nullable|integer|min:1|max:5',
        'tip_rate'        => 'nullable|numeric|min:0|max:10000',
        'tip_cap'         => 'nullable|numeric|min:0|max:99999999',
        'phases'          => 'nullable|array|min:1',
        'phases.*'        => 'in:opening,morning,lunch_rush,afternoon',
        'rarity'          => 'nullable|integer|min:1|max:10',
    ] + self::GUEST_ORDER_RULES;

    public function __construct(private readonly GuestlistService $guestlistService, private readonly GuestlistFillService $fillService)
    {
    }

    /**
     * Gets the guestlist along with the recipes and tags an order can be set from
     * @param Request $request The request parameters as given by Laravel
     * @param string $restaurant_uuid The uuid of the restaurant
     * @return JsonResponse The guestlist state in JSON format
     */
    public function getGuestlist(Request $request, string $restaurant_uuid): JsonResponse
    {
        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->notFound('Restaurant');
        }

        return $this->respond(Response::HTTP_OK, 'Guestlist found', $this->getState($restaurant, $request));
    }

    /**
     * Creates a group on the guestlist
     * @param Request $request The request parameters as given by Laravel
     * @param string $restaurant_uuid The uuid of the restaurant
     * @return JsonResponse The uuid of the group and the updated guestlist state in JSON format
     */
    public function createGroup(Request $request, string $restaurant_uuid): JsonResponse
    {
        $invalid = $this->validateRequest($request, $this->getGroupRules());
        if ($invalid !== null) {
            return $invalid;
        }

        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->notFound('Restaurant');
        }

        $group = new GuestGroup();
        $group->restaurant_uuid = $restaurant->uuid;
        $group->date = $this->getDate($restaurant, $request);
        $this->fillGroup($group, $request);
        $group->save();

        return $this->respond(Response::HTTP_CREATED, 'Group created', ['uuid' => $group->uuid] + $this->getState($restaurant, $request));
    }

    /**
     * Updates a group on the guestlist. Any field that is left out keeps its current value
     * @param Request $request The request parameters as given by Laravel
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $group_uuid The uuid of the group
     * @return JsonResponse The updated guestlist state in JSON format
     */
    public function editGroup(Request $request, string $restaurant_uuid, string $group_uuid): JsonResponse
    {
        $invalid = $this->validateRequest($request, $this->getGroupRules());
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

        $this->fillGroup($group, $request);
        $group->save();
        $group->Guests()->update(['date' => $group->date, 'phase' => $group->phase]);

        return $this->respond(Response::HTTP_OK, 'Group updated', $this->getState($restaurant, $request));
    }

    /**
     * Deletes a group from the guestlist, leaving its guests on the day without a group
     * @param Request $request The request parameters as given by Laravel
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $group_uuid The uuid of the group
     * @return JsonResponse The updated guestlist state in JSON format
     */
    public function deleteGroup(Request $request, string $restaurant_uuid, string $group_uuid): JsonResponse
    {
        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->notFound('Restaurant');
        }

        $group = $this->findInRestaurant(GuestGroup::class, $restaurant, $group_uuid);
        if ($group === null) {
            return $this->notFound('Group');
        }

        $group->delete();

        return $this->respond(Response::HTTP_OK, 'Group deleted', $this->getState($restaurant, $request));
    }

    /**
     * Adds a customer or a random guest to a day, either in a group or on its own. A random guest is made from a preset
     * anew each time the group arrives, so a preset can be added more than once
     * @param Request $request The request parameters as given by Laravel
     * @param string $restaurant_uuid The uuid of the restaurant
     * @return JsonResponse The uuid of the guest and the updated guestlist state in JSON format
     */
    public function addGuest(Request $request, string $restaurant_uuid): JsonResponse
    {
        $invalid = $this->validateRequest($request, [
            'customer_uuid' => 'nullable|string|max:255',
            'preset_uuid'   => 'nullable|string|max:255',
            'group_uuid'    => 'nullable|string|max:255',
            'date'          => 'nullable|date_format:Y-m-d',
            'phase'         => 'nullable|in:' . implode(',', GuestPhase::all()),
        ]);
        if ($invalid !== null) {
            return $invalid;
        }

        if ($request->filled('customer_uuid') === $request->filled('preset_uuid')) {
            return $this->respond(Response::HTTP_BAD_REQUEST, 'Choose either a customer or a preset');
        }

        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->notFound('Restaurant');
        }

        $guest = new Guest();
        $guest->restaurant_uuid = $restaurant->uuid;
        $guest->date = $this->getDate($restaurant, $request);
        $guest->phase = $request->get('phase', GuestPhase::OPENING);

        if ($request->filled('group_uuid')) {
            $group = $this->findInRestaurant(GuestGroup::class, $restaurant, $request->get('group_uuid'));
            if ($group === null) {
                return $this->notFound('Group');
            }

            $guest->group_uuid = $group->uuid;
            $guest->date = $group->date;
            $guest->phase = $group->phase;
        }

        if ($request->filled('customer_uuid')) {
            $customer = $this->findInRestaurant(Customer::class, $restaurant, $request->get('customer_uuid'));
            if ($customer === null) {
                return $this->notFound('Customer');
            }

            $listed = Guest::where('restaurant_uuid', $restaurant->uuid)->where('customer_uuid', $customer->uuid)->whereDate('date', $guest->date)->exists();
            if ($listed) {
                return $this->respond(Response::HTTP_BAD_REQUEST, 'Customer is already on the guestlist');
            }

            $guest->customer_uuid = $customer->uuid;
            $this->guestlistService->recallOrder($guest);
        } else {
            $preset = $this->findInRestaurant(GuestPreset::class, $restaurant, $request->get('preset_uuid'));
            if ($preset === null) {
                return $this->notFound('Preset');
            }

            $guest->preset_uuid = $preset->uuid;
        }
        $guest->save();
        $this->admitDuringService($restaurant);

        return $this->respond(Response::HTTP_CREATED, 'Guest added', ['uuid' => $guest->uuid] + $this->getState($restaurant, $request));
    }

    /**
     * Moves a guest into a group, or out of its group so it is on its own. Moving into a group puts the guest on that
     * group's day and in its phase
     * @param Request $request The request parameters as given by Laravel
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $guest_uuid The uuid of the guest
     * @return JsonResponse The updated guestlist state in JSON format
     */
    public function moveGuest(Request $request, string $restaurant_uuid, string $guest_uuid): JsonResponse
    {
        $invalid = $this->validateRequest($request, ['group_uuid' => 'nullable|string|max:255']);
        if ($invalid !== null) {
            return $invalid;
        }

        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->notFound('Restaurant');
        }

        $guest = $this->findInRestaurant(Guest::class, $restaurant, $guest_uuid);
        if ($guest === null) {
            return $this->notFound('Guest');
        }

        if ($request->filled('group_uuid')) {
            $group = $this->findInRestaurant(GuestGroup::class, $restaurant, $request->get('group_uuid'));
            if ($group === null) {
                return $this->notFound('Group');
            }

            $guest->group_uuid = $group->uuid;
            $guest->date = $group->date;
            $guest->phase = $group->phase;
        } else {
            $guest->group_uuid = null;
        }
        $guest->save();

        return $this->respond(Response::HTTP_OK, 'Guest moved', $this->getState($restaurant, $request));
    }

    /**
     * Updates the phase or quantity of a guest, or the order of a customer on the guestlist. Any field that is left out
     * keeps its current value. A random guest set to more than one is put in a group of their own if they have none
     * @param Request $request The request parameters as given by Laravel
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $guest_uuid The uuid of the guest
     * @return JsonResponse The updated guestlist state in JSON format
     */
    public function editGuest(Request $request, string $restaurant_uuid, string $guest_uuid): JsonResponse
    {
        $invalid = $this->validateRequest($request, [
            'phase'           => 'nullable|in:' . implode(',', GuestPhase::all()),
            'quantity'        => 'nullable|integer|min:1|max:' . Guest::MAX_QUANTITY,
            'tip_expectation' => 'nullable|integer|min:1|max:5',
            'tip_rate'        => 'nullable|numeric|min:0|max:10000',
            'tip_cap'         => 'nullable|numeric|min:0|max:99999999',
        ] + self::GUEST_ORDER_RULES);
        if ($invalid !== null) {
            return $invalid;
        }

        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->notFound('Restaurant');
        }

        $guest = $this->findInRestaurant(Guest::class, $restaurant, $guest_uuid);
        if ($guest === null) {
            return $this->notFound('Guest');
        }

        if ($request->filled('phase') && $guest->group_uuid === null) {
            $guest->phase = $request->get('phase');
        }

        // A random guest takes its order from the preset, so only its phase and quantity can be set
        if ($guest->preset_uuid !== null) {
            if ($request->except(['date', 'phase', 'quantity']) !== []) {
                return $this->respond(Response::HTTP_BAD_REQUEST, 'A random guest is edited through its preset');
            }

            if ($request->filled('quantity')) {
                $guest->quantity = (int) $request->get('quantity');
            }

            // Only a group can be sent to the entrance, so several guests arriving together are put in one
            if ($guest->quantity > 1 && $guest->group_uuid === null) {
                $group = new GuestGroup();
                $group->restaurant_uuid = $restaurant->uuid;
                $group->date = $guest->date;
                $group->phase = $guest->phase;
                $group->save();

                $guest->group_uuid = $group->uuid;
            }

            $guest->save();
            return $this->respond(Response::HTTP_OK, 'Guest updated', $this->getState($restaurant, $request));
        }

        return $this->saveGuest($guest, $request, $restaurant);
    }

    /**
     * Suggests random guests to fill a day with, without adding them
     * @param Request $request The request parameters as given by Laravel
     * @param string $restaurant_uuid The uuid of the restaurant
     * @return JsonResponse The suggested guests as phase, preset_uuid and quantity, along with the guestlist state
     */
    public function suggestFill(Request $request, string $restaurant_uuid): JsonResponse
    {
        $invalid = $this->validateRequest($request, [
            'ranges'       => 'required|array',
            'ranges.*.min' => 'required|integer|min:0|max:100',
            'ranges.*.max' => 'required|integer|min:0|max:100|gte:ranges.*.min',
        ]);
        if ($invalid !== null) {
            return $invalid;
        }

        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->notFound('Restaurant');
        }

        $ranges = array_intersect_key($request->get('ranges'), array_flip(GuestPhase::all()));

        return $this->respond(Response::HTTP_OK, 'Guests suggested', ['suggestion' => $this->fillService->suggest($restaurant, $ranges)] + $this->getState($restaurant, $request));
    }

    /**
     * Adds the random guests of a suggestion to a day, as confirmed and edited by the user
     * @param Request $request The request parameters as given by Laravel
     * @param string $restaurant_uuid The uuid of the restaurant
     * @return JsonResponse The updated guestlist state in JSON format
     */
    public function fillDay(Request $request, string $restaurant_uuid): JsonResponse
    {
        $invalid = $this->validateRequest($request, [
            'entries'               => 'required|array|max:200',
            'entries.*.preset_uuid' => 'required|string|max:255',
            'entries.*.phase'       => 'required|in:opening,morning,lunch_rush,afternoon',
            'entries.*.quantity'    => 'required|integer|min:1|max:' . Guest::MAX_QUANTITY,
        ]);
        if ($invalid !== null) {
            return $invalid;
        }

        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->notFound('Restaurant');
        }

        $entries = $request->get('entries');
        $uuids = array_values(array_unique(array_column($entries, 'preset_uuid')));
        if (GuestPreset::where('restaurant_uuid', $restaurant->uuid)->whereIn('uuid', $uuids)->count() !== count($uuids)) {
            return $this->notFound('Preset');
        }

        $this->fillService->fill($restaurant, $this->getDate($restaurant, $request), $entries);
        $this->admitDuringService($restaurant);

        return $this->respond(Response::HTTP_CREATED, 'Day filled', $this->getState($restaurant, $request));
    }

    /**
     * Deletes a guest from the guestlist
     * @param Request $request The request parameters as given by Laravel
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $guest_uuid The uuid of the guest
     * @return JsonResponse The updated guestlist state in JSON format
     */
    public function deleteGuest(Request $request, string $restaurant_uuid, string $guest_uuid): JsonResponse
    {
        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->notFound('Restaurant');
        }

        $guest = $this->findInRestaurant(Guest::class, $restaurant, $guest_uuid);
        if ($guest === null) {
            return $this->notFound('Guest');
        }

        $guest->delete();

        return $this->respond(Response::HTTP_OK, 'Guest deleted', $this->getState($restaurant, $request));
    }

    /**
     * Saves a random guest preset
     * @param Request $request The request parameters as given by Laravel
     * @param string $restaurant_uuid The uuid of the restaurant
     * @return JsonResponse The uuid of the preset and the updated guestlist state in JSON format
     */
    public function createPreset(Request $request, string $restaurant_uuid): JsonResponse
    {
        $invalid = $this->validateRequest($request, ['name' => 'required|string|max:64'] + self::GUEST_RULES);
        if ($invalid !== null) {
            return $invalid;
        }

        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->notFound('Restaurant');
        }

        $preset = new GuestPreset();
        $preset->restaurant_uuid = $restaurant->uuid;
        $preset->name = $request->get('name');

        return $this->savePreset($preset, $request, $restaurant, Response::HTTP_CREATED, 'Preset created');
    }

    /**
     * Updates a random guest preset. Any field that is left out keeps its current value
     * @param Request $request The request parameters as given by Laravel
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $preset_uuid The uuid of the preset
     * @return JsonResponse The updated guestlist state in JSON format
     */
    public function editPreset(Request $request, string $restaurant_uuid, string $preset_uuid): JsonResponse
    {
        $invalid = $this->validateRequest($request, ['name' => 'nullable|string|max:64'] + self::GUEST_RULES);
        if ($invalid !== null) {
            return $invalid;
        }

        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->notFound('Restaurant');
        }

        $preset = $this->findInRestaurant(GuestPreset::class, $restaurant, $preset_uuid);
        if ($preset === null) {
            return $this->notFound('Preset');
        }

        $preset->name = $request->get('name', $preset->name);

        return $this->savePreset($preset, $request, $restaurant, Response::HTTP_OK, 'Preset updated');
    }

    /**
     * Deletes a random guest preset, along with the random guests on the guestlist that use it
     * @param Request $request The request parameters as given by Laravel
     * @param string $restaurant_uuid The uuid of the restaurant
     * @param string $preset_uuid The uuid of the preset
     * @return JsonResponse The updated guestlist state in JSON format
     */
    public function deletePreset(Request $request, string $restaurant_uuid, string $preset_uuid): JsonResponse
    {
        $restaurant = $this->getRestaurant($restaurant_uuid);
        if ($restaurant === null) {
            return $this->notFound('Restaurant');
        }

        $preset = $this->findInRestaurant(GuestPreset::class, $restaurant, $preset_uuid);
        if ($preset === null) {
            return $this->notFound('Preset');
        }

        $preset->delete();

        return $this->respond(Response::HTTP_OK, 'Preset deleted', $this->getState($restaurant, $request));
    }

    /**
     * Schedules the guests that were added to the current day while its service is running, so they show up that day
     * @param Restaurant $restaurant The restaurant
     */
    private function admitDuringService(Restaurant $restaurant): void
    {
        if (!$restaurant->isInService()) return;

        $this->guestlistService->admitArrivals($restaurant);
    }

    /**
     * Gets the rules for a group's day and phase
     * @return array The rules
     */
    private function getGroupRules(): array
    {
        return [
            'date'  => 'nullable|date_format:Y-m-d',
            'phase' => 'nullable|in:' . implode(',', GuestPhase::all()),
        ];
    }

    /**
     * Sets the day and phase of a group from the fields that are given
     * @param GuestGroup $group The group
     * @param Request $request The request parameters as given by Laravel
     */
    private function fillGroup(GuestGroup $group, Request $request): void
    {
        if ($request->filled('date')) {
            $group->date = $request->get('date');
        }
        if ($request->filled('phase')) {
            $group->phase = $request->get('phase');
        }
    }

    /**
     * Sets the order of a guest on the guestlist from the fields that are given and saves it
     * @param Guest $guest The guest
     * @param Request $request The request parameters as given by Laravel
     * @param Restaurant $restaurant The restaurant
     * @return JsonResponse The updated guestlist state, or the reason the order is invalid
     */
    private function saveGuest(Guest $guest, Request $request, Restaurant $restaurant): JsonResponse
    {
        $invalid = $this->fillOrder($guest, $request, $restaurant);
        if ($invalid !== null) {
            return $invalid;
        }
        $guest->save();
        $this->guestlistService->rememberOrder($guest);

        $customer = $guest->Customer;
        if ($request->filled('tip_expectation')) {
            $customer->tip_expectation = (int) $request->get('tip_expectation');
        }
        if ($request->filled('tip_rate')) {
            $customer->tip_rate = round((float) $request->get('tip_rate'), 2);
        }
        if ($request->filled('tip_cap')) {
            $customer->tip_cap = round((float) $request->get('tip_cap'), 2);
        }
        $customer->save();

        return $this->respond(Response::HTTP_OK, 'Guest updated', $this->getState($restaurant, $request));
    }

    /**
     * Sets the details and order of a preset from the fields that are given and saves them
     * @param GuestPreset $preset The preset
     * @param Request $request The request parameters as given by Laravel
     * @param Restaurant $restaurant The restaurant
     * @param int $status The status code on success
     * @param string $message The message on success
     * @return JsonResponse The uuid of the preset and the updated guestlist state, or the reason the order is invalid
     */
    private function savePreset(GuestPreset $preset, Request $request, Restaurant $restaurant, int $status, string $message): JsonResponse
    {
        $invalid = $this->fillOrder($preset, $request, $restaurant);
        if ($invalid !== null) {
            return $invalid;
        }

        foreach (['hidden_name', 'description'] as $field) {
            if ($request->has($field)) {
                $preset->{$field} = $request->filled($field) ? trim($request->get($field)) : null;
            }
        }
        if ($request->filled('tip_expectation')) {
            $preset->tip_expectation = (int) $request->get('tip_expectation');
        }
        if ($request->filled('tip_rate')) {
            $preset->tip_rate = round((float) $request->get('tip_rate'), 2);
        }
        if ($request->filled('tip_cap')) {
            $preset->tip_cap = round((float) $request->get('tip_cap'), 2);
        }
        if ($request->has('phases')) {
            // Every phase is the same as no limit
            $phases = array_values(array_unique($request->get('phases') ?? []));
            $preset->phases = count($phases) === 0 || count($phases) === count(GuestPhase::all()) ? null : $phases;
        }
        if ($request->filled('rarity')) {
            $preset->rarity = (int) $request->get('rarity');
        }
        $preset->save();

        return $this->respond($status, $message, ['uuid' => $preset->uuid] + $this->getState($restaurant, $request));
    }

    /**
     * Sets the budget, whether prepared meals are preferred, whether the order is left to the waiter, the options of
     * the order and how long they stay from the fields that are given
     * @param Guest|GuestPreset $model The guest or preset
     * @param Request $request The request parameters as given by Laravel
     * @param Restaurant $restaurant The restaurant
     * @return JsonResponse|null The reason the order is invalid, or null when it is fine
     */
    private function fillOrder(Guest|GuestPreset $model, Request $request, Restaurant $restaurant): ?JsonResponse
    {
        if ($request->has('auto_order')) {
            $order = $this->resolveOrder($request, $restaurant);
            if ($order instanceof JsonResponse) {
                return $order;
            }

            $model->auto_order = $order;
        }
        if ($request->has('meals')) {
            $model->meals = $this->resolveMeals($request);
        }
        if ($request->has('budget')) {
            $model->budget = $request->filled('budget') ? round((float) $request->get('budget'), 2) : null;
        }
        foreach (['kitchen_preference', 'sales_preference', 'menu_preference'] as $field) {
            if ($request->filled($field)) {
                $model->$field = $request->get($field);
            }
        }
        if ($request->has('manual_order')) {
            $model->manual_order = $request->boolean('manual_order');
        }
        foreach (['stay_min', 'stay_max', 'extension_min', 'extension_max'] as $field) {
            if ($request->filled($field)) {
                $model->$field = (int) $request->get($field);
            }
        }
        if ($request->filled('max_stay')) {
            $model->max_stay = (int) $request->get('max_stay');
        }

        return null;
    }

    /**
     * Gets the options of an order from the request, each either a recipe of the restaurant or criteria to find one by
     * @param Request $request The request parameters as given by Laravel
     * @param Restaurant $restaurant The restaurant
     * @return array|JsonResponse|null The options, null for none, or the reason one is invalid
     */
    private function resolveOrder(Request $request, Restaurant $restaurant): array|JsonResponse|null
    {
        $order = [];
        foreach ($request->get('auto_order') ?? [] as $entry) {
            $recipeUuid = $this->normalizeText($entry['recipe_uuid'] ?? null);
            // A set recipe has no criteria, and criteria only use substitutes for when nothing fits them
            $chance = (int) ($entry['chance'] ?? AutoOrderService::DEFAULT_CHANCE);
            $meal = $entry['meal'] ?? OrderMeal::MAIN;
            $option = $recipeUuid !== null ? [
                'recipe_uuid' => $recipeUuid,
                'meal' => $meal,
                'chance' => $chance,
                'accepts_substitutes' => (bool) ($entry['accepts_substitutes'] ?? false),
                'accepts_variants' => (bool) ($entry['accepts_variants'] ?? false),
            ] : [
                'recipe_uuid' => null,
                'meal' => $meal,
                'chance' => $chance,
                'recommendation' => (bool) ($entry['recommendation'] ?? false),
                'accepts_substitutes' => (bool) ($entry['accepts_substitutes'] ?? false),
                'type' => $this->normalizeText($entry['type'] ?? null),
                'categories' => Recipe::splitTags(implode(',', $entry['categories'] ?? [])),
                'forbidden_categories' => Recipe::splitTags(implode(',', $entry['forbidden_categories'] ?? [])),
                'tags' => Recipe::splitTags(implode(',', $entry['tags'] ?? [])),
                'forbidden_tags' => Recipe::splitTags(implode(',', $entry['forbidden_tags'] ?? [])),
                'ingredients' => Recipe::splitTags(implode(',', $entry['ingredients'] ?? [])),
                'forbidden_ingredients' => Recipe::splitTags(implode(',', $entry['forbidden_ingredients'] ?? [])),
                'budget' => isset($entry['budget']) && $entry['budget'] !== '' ? round((float) $entry['budget'], 2) : null,
            ];

            if ($recipeUuid === null && $option['type'] === null) {
                return $this->respond(Response::HTTP_BAD_REQUEST, 'Choose a recipe or a type for each order option');
            }

            if ($recipeUuid !== null && $this->findInRestaurant(Recipe::class, $restaurant, $recipeUuid) === null) {
                return $this->notFound('Recipe');
            }

            $order[] = $option;
        }

        return $order === [] ? null : $order;
    }

    /**
     * Gets the budget and chance of the lunch and extended meals from the request. The main meal has no chance and uses
     * the budget of the guest
     * @param Request $request The request parameters as given by Laravel
     * @return array|null The budget and chance of each meal that is given, or null for none
     */
    private function resolveMeals(Request $request): ?array
    {
        $meals = [];
        foreach ([OrderMeal::LUNCH, OrderMeal::EXTENDED] as $meal) {
            $entry = $request->get('meals')[$meal] ?? null;
            if ($entry === null) continue;

            $budget = $entry['budget'] ?? null;
            $meals[$meal] = [
                'chance' => (int) ($entry['chance'] ?? GuestlistService::DEFAULT_MEAL_CHANCE),
                'budget' => $budget !== null && $budget !== '' ? round((float) $budget, 2) : null,
            ];
        }

        return $meals === [] ? null : $meals;
    }

    /**
     * Tidies up text as entered, where empty text means none
     * @param string|null $text The text as entered
     * @return string|null The text, or null for none
     */
    private function normalizeText(?string $text): ?string
    {
        $text = trim($text ?? '');
        return $text === '' ? null : $text;
    }

    /**
     * Gets the day being viewed, which is the restaurant's current day when the request has none or an invalid one
     * @param Restaurant $restaurant The restaurant
     * @param Request $request The request parameters as given by Laravel
     * @return string The day, as Y-m-d
     */
    private function getDate(Restaurant $restaurant, Request $request): string
    {
        $date = $request->get('date');
        return is_string($date) && Carbon::hasFormat($date, 'Y-m-d') ? $date : $restaurant->date->format('Y-m-d');
    }

    /**
     * Builds the guestlist state: the groups and loose guests of the requested day, the customers that can be added, the
     * recipes an order can be set from, and the tags in use
     * @param Restaurant $restaurant The restaurant
     * @param Request $request The request parameters as given by Laravel
     * @return array The guestlist state
     */
    private function getState(Restaurant $restaurant, Request $request): array
    {
        $date = $this->getDate($restaurant, $request);

        return [
            'date' => $date,
            'groups' => $this->guestlistService->describeGroups($restaurant, $date),
            'unassigned' => $this->guestlistService->describeUnassigned($restaurant, $date),
            'customers' => $this->guestlistService->describeCustomers($restaurant),
            'presets' => $this->guestlistService->describePresets($restaurant),
            'recipes' => Recipe::where('restaurant_uuid', $restaurant->uuid)->with('Ingredients')->orderBy('name')->get()
                ->map(fn (Recipe $recipe) => [
                    'uuid' => $recipe->uuid,
                    'name' => $recipe->name,
                    'type' => $recipe->type,
                    'category' => $recipe->category,
                    'tags' => $recipe->getAllTags(),
                    'price' => $recipe->price,
                ])->values()->all(),
            'ingredients' => Ingredient::where('restaurant_uuid', $restaurant->uuid)->orderBy('name')->get(['uuid', 'name'])->all(),
            'tag_counts' => $this->guestlistService->countTags($restaurant),
        ];
    }
}
