<?php

namespace App\Service\DnD\Restaurant;

use Carbon\Carbon;
use App\Enum\DnD\Restaurant\WorkStation;
use App\Models\Auth\User;
use App\Models\DnD\Restaurant\Boost;
use App\Models\DnD\Restaurant\Customer;
use App\Models\DnD\Restaurant\Employee;
use App\Models\DnD\Restaurant\Restaurant;
use App\Models\DnD\Restaurant\RestaurantUser;
use App\Models\DnD\Restaurant\Room;
use App\Models\DnD\Restaurant\Table;
use App\Models\DnD\Restaurant\Work;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class FloorService
{
    public function __construct(
        private readonly GuestlistService $guestlistService,
        private readonly CustomerHistoryService $historyService,
    ) {
    }

    /**
     * Builds the floor state of a restaurant: its rooms, its tables along with the room each is placed in, and its
     * customers along with the table each is seated at, its employees, its players, and its boosts
     * @param Restaurant $restaurant The restaurant to build the state for
     * @return array The floor state
     */
    public function getFloor(Restaurant $restaurant): array
    {
        $rooms = Room::where('restaurant_uuid', $restaurant->uuid)->orderBy('order')->orderBy('created_at')->get();
        $tables = Table::where('restaurant_uuid', $restaurant->uuid)->withCount('Customers')->orderBy('name')->get();
        // Players only know customers by their hidden name until it is revealed, and don't know how they tip
        $user = Auth::user();
        $player = $user !== null && $restaurant->isPlayer($user);
        $now = $restaurant->getNow();
        // Temporary customers are only known while they are at the restaurant
        $customers = Customer::where('restaurant_uuid', $restaurant->uuid)
            ->where(fn ($query) => $query->whereNull('guest_uuid')->orWhereNotNull('table_uuid')->orWhereNotNull('entered_at'))->get()
            ->sortBy(fn (Customer $customer) => strtolower($customer->getShownName()));
        $seating = Work::where('restaurant_uuid', $restaurant->uuid)->whereNotNull('customer_uuid')->get()->keyBy('customer_uuid');
        $employees = Employee::where('restaurant_uuid', $restaurant->uuid)->with('Player')->orderBy('name')->get();
        $players = RestaurantUser::where('restaurant_uuid', $restaurant->uuid)->where('role', RestaurantUser::ROLE_PLAYER)
            ->with('User')->get()->sortBy(fn (RestaurantUser $access) => strtolower($access->User->username));

        return [
            'rooms' => $rooms->map(fn (Room $room) => [
                'uuid' => $room->uuid,
                'name' => $room->name,
                'background_image' => $room->background_image !== null ? asset('img/' . $room->background_image) : null,
            ])->values()->all(),
            'tables' => $tables->map(fn (Table $table) => [
                'uuid' => $table->uuid,
                'name' => $table->name,
                'capacity' => $table->capacity,
                'room_uuid' => $table->room_uuid,
                'seated' => (int) $table->customers_count,
                // The satisfaction from the cleaning skill of whoever cleaned it, until a group is seated there, or null while it is dirty
                'clean_bonus' => $table->clean_bonus,
            ])->values()->all(),
            'customers' => $customers->map(fn (Customer $customer) => [
                'uuid' => $customer->uuid,
                'name' => $customer->getShownName(),
                'revealed' => $customer->revealed,
                'temporary' => $customer->guest_uuid !== null,
                'description' => $customer->description,
                // What they went through at the restaurant, or null for a temporary customer
                'history' => $this->historyService->describe($customer),
                'table_uuid' => $customer->table_uuid,
                'seat' => $customer->seat,
                'group' => $customer->table_group,
                // Waiting at the entrance to be seated, since when in the restaurant's time, which orders the entrance
                'at_entrance' => $customer->table_uuid === null && $customer->entered_at !== null,
                'entered_at' => $customer->table_uuid === null ? $customer->entered_at?->format('Y-m-d H:i:s') : null,
                // The group of the guestlist they arrived with, whose party is seated together
                'party_uuid' => $customer->guest_group_uuid,
                // Where a waiter is taking them, while they are on their way there from the entrance
                'seating' => isset($seating[$customer->uuid])
                    ? ['table_uuid' => $seating[$customer->uuid]->table_uuid, 'seat' => $seating[$customer->uuid]->seat, 'group' => $seating[$customer->uuid]->group]
                    : null,
            ] + ($player ? [
                'leaving_soon' => $this->guestlistService->isLeavingSoon($customer, $now),
            ] : [
                // What players see until the name is revealed, and how the customer tips
                'hidden_name' => $customer->hidden_name,
                'tip_expectation' => $customer->tip_expectation,
                'tip_rate' => $customer->tip_rate,
                'tip_cap' => $customer->tip_cap,
                'eating_speed' => $customer->eating_speed,
                'visit' => $this->guestlistService->describeVisit($customer),
            ]))->values()->all(),
            'employees' => $employees->map(fn (Employee $employee) => [
                'uuid' => $employee->uuid,
                'name' => $employee->name,
                'icon' => $employee->icon !== null ? asset('img/' . $employee->icon) : null,
                'cleaning_skill' => $employee->cleaning_skill,
                'plating_skill' => $employee->plating_skill,
                'prep_speed' => $employee->prep_speed,
                'prep_quality' => $employee->prep_quality,
                'capacity' => $employee->capacity,
                'cooking_quality' => $employee->cooking_quality,
                'hospitality' => $employee->hospitality,
                'waiting_capacity' => $employee->waiting_capacity,
                'player_uuid' => $employee->player_uuid,
                'player_name' => $employee->Player?->username,
            ])->values()->all(),
            // The groups expected during the day, which only whoever runs the restaurant knows of
            'guest_groups' => $player ? [] : $this->guestlistService->describeGroups($restaurant),
            // Boosts the restaurant can activate during service
            'boosts' => Boost::where('restaurant_uuid', $restaurant->uuid)->orderBy('name')->get()
            ->map(fn (Boost $boost) => [
                'uuid' => $boost->uuid,
                'name' => $boost->name,
                // What it can be activated on, of the Boost::TARGET constants
                'targets' => $boost->targets ?? [],
                'speed_bonus' => $boost->speed_bonus,
                'minutes_off' => $boost->minutes_off,
                'quality_bonus' => $boost->quality_bonus,
                'fresh_for_bonus' => $boost->fresh_for_bonus,
                'duration' => $boost->duration,
            ])->values()->all(),
            // The users invited to play, who control the employees assigned to them
            'players' => $players->map(fn (RestaurantUser $access) => [
                'uuid' => $access->user_uuid,
                'username' => $access->User->username,
            ])->values()->all(),
        ];
    }

    /**
     * Invites a user to play in the restaurant, giving them access as a player
     * @param Restaurant $restaurant The restaurant
     * @param User $user The user
     * @throws InvalidArgumentException Thrown when the user owns the restaurant or already has access to it
     */
    public function invitePlayer(Restaurant $restaurant, User $user): void
    {
        if ($restaurant->hasAccess($user)) {
            throw new InvalidArgumentException($user->username . ' already has access to ' . $restaurant->name);
        }

        $access = new RestaurantUser();
        $access->restaurant_uuid = $restaurant->uuid;
        $access->user_uuid = $user->uuid;
        $access->role = RestaurantUser::ROLE_PLAYER;
        $access->save();
    }

    /**
     * Removes a player from the restaurant, along with their access. Their employees are no longer controlled by anyone
     * @param Restaurant $restaurant The restaurant
     * @param RestaurantUser $access The player's access
     */
    public function removePlayer(Restaurant $restaurant, RestaurantUser $access): void
    {
        DB::transaction(function () use ($restaurant, $access) {
            Employee::where('restaurant_uuid', $restaurant->uuid)->where('player_uuid', $access->user_uuid)->update(['player_uuid' => null]);
            $access->delete();
        });
    }

    /**
     * Checks whether a user is one of the restaurant's players, who employees can be assigned to
     * @param Restaurant $restaurant The restaurant
     * @param string $userUuid The uuid of the user
     * @return bool Whether they are a player
     */
    public function isPlayer(Restaurant $restaurant, string $userUuid): bool
    {
        return RestaurantUser::where('restaurant_uuid', $restaurant->uuid)->where('user_uuid', $userUuid)
            ->where('role', RestaurantUser::ROLE_PLAYER)->exists();
    }

    /**
     * Seats a customer on a seat of a table, or unseats them when no table is given
     * @param Customer $customer The customer to seat
     * @param Table|null $table The table to seat them at, or null to unseat them
     * @param int|null $seat The seat at the table, from 1 up to its capacity
     * @param Carbon|null $toEntrance When unseating, when they arrive back at the entrance, or null when they leave
     * @param Carbon|null $pickedUp When they stopped waiting at the entrance, as a waiter came to seat them, in the
     *                              restaurant's time. The minutes until then count against the service of their table
     * @param int|null $group The group of the table to seat them in. By default they stay in the group they are in at
     *                        that table, or join the first group there
     * @throws InvalidArgumentException Thrown when the seat does not exist at the table or is already taken
     */
    public function seatCustomer(
        Customer $customer, ?Table $table, ?int $seat, ?Carbon $toEntrance = null, ?Carbon $pickedUp = null, ?int $group = null,
    ): void
    {
        if ($table === null) {
            $this->unseatCustomer($customer, $toEntrance);
            return;
        }

        DB::transaction(function () use ($customer, $table, $seat, $pickedUp, $group) {
            $this->assertSeatFree($customer, $table, $seat);
            $group ??= $customer->table_uuid === $table->uuid ? $customer->table_group : $this->getFirstGroup($table);

            // A customer seated straight away isn't on their way anymore, nor waiting at the entrance
            Work::where('customer_uuid', $customer->uuid)->delete();
            $this->cancelCleaning($table);
            $customer->clean_bonus = $customer->table_uuid === $table->uuid ? $customer->clean_bonus : $this->takeClean($table, $group);

            if ($customer->entered_at !== null && $pickedUp !== null) {
                $customer->entrance_wait = max(0, intdiv($pickedUp->getTimestamp() - $customer->entered_at->getTimestamp(), 60));
            }

            $customer->table_uuid = $table->uuid;
            $customer->seat = $seat;
            $customer->table_group = $group;
            $customer->entered_at = null;
            $customer->save();
        });
    }

    /**
     * Calls off the cleaning of a table that is queued or being cleaned, as a customer is seated there
     * @param Table $table The table
     */
    public function cancelCleaning(Table $table): void
    {
        Work::where('station', WorkStation::TABLE_CLEANING->value)->where('table_uuid', $table->uuid)->delete();
    }

    /**
     * Takes the clean status of a table for a group being seated there, leaving the table dirty. The group keeps the
     * bonus, so those seated after the first of them have it as well
     * @param Table $table The table
     * @param int $group The group of the table
     * @return float The clean bonus, or 0 when the table wasn't clean and nobody in the group has one
     */
    private function takeClean(Table $table, int $group): float
    {
        $table = Table::where('uuid', $table->uuid)->lockForUpdate()->first();
        if ($table->clean_bonus === null) {
            return (float) Customer::where('table_uuid', $table->uuid)->where('table_group', $group)->max('clean_bonus');
        }

        $bonus = $table->clean_bonus;
        $table->clean_bonus = null;
        $table->save();

        return $bonus;
    }

    /**
     * Gets the groups at a table, which are those of the customers seated there and of those on their way
     * @param Table $table The table
     * @return int[] The group numbers, from the lowest
     */
    public function getGroups(Table $table): array
    {
        return Customer::where('table_uuid', $table->uuid)->whereNotNull('table_group')->pluck('table_group')
            ->merge(Work::where('table_uuid', $table->uuid)->whereNotNull('customer_uuid')->whereNotNull('group')->pluck('group'))
            ->unique()->sort()->values()->all();
    }

    /**
     * Gets the group a customer joins at a table when none is chosen: the first one there, or 1 at an empty table
     * @param Table $table The table
     * @return int The group number
     */
    public function getFirstGroup(Table $table): int
    {
        return $this->getGroups($table)[0] ?? 1;
    }

    /**
     * Checks that a seat at a table exists and is free for a customer: nobody else sits there, nor is on their way
     * there with a waiter
     * @param Customer $customer The customer to seat
     * @param Table $table The table
     * @param int|null $seat The seat, from 1 up to the table's capacity
     * @throws InvalidArgumentException Thrown when the seat does not exist at the table or is already taken
     */
    public function assertSeatFree(Customer $customer, Table $table, ?int $seat): void
    {
        if ($seat === null || $seat < 1 || $seat > $table->capacity) {
            throw new InvalidArgumentException($table->name . ' has no seat ' . $seat);
        }

        $taken = Customer::where('table_uuid', $table->uuid)->where('seat', $seat)->where('uuid', '!=', $customer->uuid)
            ->lockForUpdate()->exists()
            || Work::where('table_uuid', $table->uuid)->where('seat', $seat)->whereNotNull('customer_uuid')
                ->where('customer_uuid', '!=', $customer->uuid)->exists();

        if ($taken) {
            throw new InvalidArgumentException('That seat is already taken');
        }
    }

    /**
     * Gets the seats of a table that are free for customers to be seated on: nobody else sits there, nor is on their
     * way there with a waiter
     * @param Table $table The table
     * @param string[] $customers The uuids of the customers that are to be seated, whose own reserved seats count as free
     * @return int[] The free seats, from the lowest
     */
    public function getFreeSeats(Table $table, array $customers = []): array
    {
        $taken = Customer::where('table_uuid', $table->uuid)->whereNotIn('uuid', $customers)->pluck('seat')
            ->merge(Work::where('table_uuid', $table->uuid)->whereNotNull('customer_uuid')->whereNotIn('customer_uuid', $customers)->pluck('seat'));

        return array_values(array_diff(range(1, $table->capacity), $taken->all()));
    }

    /**
     * Unseats a customer, or calls off them being seated, either sending them back to the entrance or off the floor
     * @param Customer $customer The customer
     * @param Carbon|null $toEntrance When they arrive back at the entrance, in the restaurant's time, or null when
     *                                they leave the floor
     */
    public function unseatCustomer(Customer $customer, ?Carbon $toEntrance = null): void
    {
        DB::transaction(function () use ($customer, $toEntrance) {
            Work::where('customer_uuid', $customer->uuid)->delete();

            $customer->table_uuid = null;
            $customer->seat = null;
            $customer->table_group = null;
            $customer->clean_bonus = 0;
            $customer->entered_at = $toEntrance;
            $customer->save();
        });
    }

    /**
     * Brings a customer who isn't seated to the entrance to wait there, or sends them off the floor, calling off them
     * being seated
     * @param Customer $customer The customer
     * @param Carbon|null $at When they arrive at the entrance, in the restaurant's time, or null to send them off
     * @throws InvalidArgumentException Thrown when the customer is seated
     */
    public function setAtEntrance(Customer $customer, ?Carbon $at): void
    {
        if ($customer->table_uuid !== null) {
            throw new InvalidArgumentException($customer->getShownName() . ' is seated');
        }

        DB::transaction(function () use ($customer, $at) {
            if ($at === null) {
                Work::where('customer_uuid', $customer->uuid)->delete();
            }

            // Already waiting there, they keep their place in line
            $customer->entered_at = $at !== null ? ($customer->entered_at ?? $at) : null;
            $customer->save();
        });
    }

    /**
     * Gets the highest seat number that is occupied at a table
     * @param Table $table The table
     * @return int The highest occupied seat, or 0 when nobody is seated
     */
    public function getHighestOccupiedSeat(Table $table): int
    {
        return (int) Customer::where('table_uuid', $table->uuid)->max('seat');
    }
}
