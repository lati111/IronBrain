<?php

use Illuminate\Support\Facades\Route;

//| Authentication

Route::prefix('/auth')
    ->group(function() {
        Route::post('/login', [\App\Http\Api\Auth\UserAuthApi::class, 'attemptLogin'])
            ->name('api.auth.login');

        Route::post('/signup', [\App\Http\Api\Auth\UserAuthApi::class, 'createAccount'])
            ->name('api.auth.signup');
    });

//| Config

Route::prefix('/config')
    ->middleware(['auth:sanctum'])
    ->group(function() {

        Route::prefix('/user')
            ->middleware(['auth.permission:config.user.view'])
            ->group(function() {
                Route::post('/{user_uuid}/set_role/{role_id}', [\App\Http\Api\Config\UserConfigApi::class, 'changeRole'])
                    ->middleware('auth.permission:config.user.edit,config.user.role')
                    ->name('api.config.users.change-role');
            });

        Route::prefix('/role')
            ->middleware(['auth.permission:config.role.view'])
            ->group(function() {

                Route::prefix('/{role_id}/permission')
                    ->middleware(['auth.permission:config.role.permissions'])
                    ->group(function() {
                        Route::post('/{permission_id}/add', [\App\Http\Api\Config\RoleConfigApi::class, 'grantPermission'])
                            ->name('api.config.role.permissions.grant');

                        Route::post('/{permission_id}/remove', [\App\Http\Api\Config\RoleConfigApi::class, 'revokePermission'])
                            ->name('api.config.role.permissions.revoke');
                    });
            });
    });


//| Arsenal

Route::prefix('/arsenal')
    ->middleware('auth:sanctum')
    ->group(function() {
        Route::post('/armory/add', [\App\Http\Api\Modules\Arsenal\ArmoryApi::class, 'addItem'])
            ->name('api.arsenal.armory.add');
        Route::get('/armory/item', [\App\Http\Api\Modules\Arsenal\ArmoryApi::class, 'getItem'])
            ->name('api.arsenal.armory.item.get');
        Route::post('/armory/update', [\App\Http\Api\Modules\Arsenal\ArmoryApi::class, 'updateItem'])
            ->name('api.arsenal.armory.item.update');
        Route::post('/armory/remove', [\App\Http\Api\Modules\Arsenal\ArmoryApi::class, 'removeItem'])
            ->name('api.arsenal.armory.item.remove');
        Route::post('/armory/duplicate', [\App\Http\Api\Modules\Arsenal\ArmoryApi::class, 'duplicateItem'])
            ->name('api.arsenal.armory.item.duplicate');

        Route::post('/loadout/create', [\App\Http\Api\Modules\Arsenal\LoadoutApi::class, 'createLoadout'])
            ->name('api.arsenal.loadout.create');
        Route::post('/loadout/slot/assign', [\App\Http\Api\Modules\Arsenal\LoadoutApi::class, 'assignSlot'])
            ->name('api.arsenal.loadout.slot.assign');
        Route::post('/loadout/slot/clear', [\App\Http\Api\Modules\Arsenal\LoadoutApi::class, 'clearSlot'])
            ->name('api.arsenal.loadout.slot.clear');
        Route::post('/loadout/rename', [\App\Http\Api\Modules\Arsenal\LoadoutApi::class, 'renameLoadout'])
            ->name('api.arsenal.loadout.rename');

        Route::post('/foundry/component/set', [\App\Http\Api\Modules\Arsenal\FoundryApi::class, 'setComponentAmount'])
            ->name('api.arsenal.foundry.component.set');
        Route::post('/foundry/blueprint/craft', [\App\Http\Api\Modules\Arsenal\FoundryApi::class, 'craftBlueprint'])
            ->name('api.arsenal.foundry.blueprint.craft');
    });


//| DnD Restaurant

// Players of a restaurant may only use the routes that opt out of the manager guard
Route::prefix('/dnd/restaurant')
    ->middleware(['auth:sanctum', 'auth.permission:dnd_restaurant.access', 'dnd.restaurant.manager', 'dnd.restaurant.version'])
    ->group(function() {
        Route::post('/create', [\App\Http\Api\Modules\DnD\Restaurant\RestaurantApi::class, 'createRestaurant'])
            ->name('api.dnd.restaurant.create');
        Route::post('/{restaurant_uuid}/edit', [\App\Http\Api\Modules\DnD\Restaurant\RestaurantApi::class, 'editRestaurant'])
            ->name('api.dnd.restaurant.edit');

        Route::prefix('/{restaurant_uuid}/service')->group(function() {
            Route::get('/', [\App\Http\Api\Modules\DnD\Restaurant\ServiceApi::class, 'getService'])
                ->name('api.dnd.restaurant.service.get')
                ->withoutMiddleware('dnd.restaurant.manager');
            Route::post('/time', [\App\Http\Api\Modules\DnD\Restaurant\ServiceApi::class, 'setTime'])
                ->name('api.dnd.restaurant.service.time');
            Route::post('/serving/swift', [\App\Http\Api\Modules\DnD\Restaurant\ServiceApi::class, 'setSwiftPlating'])
                ->name('api.dnd.restaurant.service.serving.swift');
            Route::get('/summary', [\App\Http\Api\Modules\DnD\Restaurant\ServiceApi::class, 'getSummary'])
                ->name('api.dnd.restaurant.service.summary');
            Route::post('/end', [\App\Http\Api\Modules\DnD\Restaurant\ServiceApi::class, 'endService'])
                ->name('api.dnd.restaurant.service.end');

            Route::post('/meal/plan', [\App\Http\Api\Modules\DnD\Restaurant\MealApi::class, 'planMeal'])
                ->name('api.dnd.restaurant.service.meal.plan')
                ->withoutMiddleware('dnd.restaurant.manager');
            Route::post('/meal/{meal_uuid}/prepare', [\App\Http\Api\Modules\DnD\Restaurant\MealApi::class, 'prepareMeal'])
                ->name('api.dnd.restaurant.service.meal.prepare')
                ->withoutMiddleware('dnd.restaurant.manager');
            Route::post('/meal/{meal_uuid}/cook', [\App\Http\Api\Modules\DnD\Restaurant\MealApi::class, 'cookMeal'])
                ->name('api.dnd.restaurant.service.meal.cook')
                ->withoutMiddleware('dnd.restaurant.manager');
            Route::post('/meal/{meal_uuid}/reheat', [\App\Http\Api\Modules\DnD\Restaurant\MealApi::class, 'reheatMeal'])
                ->name('api.dnd.restaurant.service.meal.reheat')
                ->withoutMiddleware('dnd.restaurant.manager');
            Route::post('/meal/{meal_uuid}/skip', [\App\Http\Api\Modules\DnD\Restaurant\MealApi::class, 'skipMeal'])
                ->name('api.dnd.restaurant.service.meal.skip');
            Route::post('/meal/{meal_uuid}/serve', [\App\Http\Api\Modules\DnD\Restaurant\MealApi::class, 'serveMeal'])
                ->name('api.dnd.restaurant.service.meal.serve')
                ->withoutMiddleware('dnd.restaurant.manager');
            Route::post('/meal/{meal_uuid}/cancel', [\App\Http\Api\Modules\DnD\Restaurant\MealApi::class, 'cancelMeal'])
                ->name('api.dnd.restaurant.service.meal.cancel')
                ->withoutMiddleware('dnd.restaurant.manager');
            Route::post('/meal/{meal_uuid}/supply', [\App\Http\Api\Modules\DnD\Restaurant\MealApi::class, 'supplyMeal'])
                ->name('api.dnd.restaurant.service.meal.supply')
                ->withoutMiddleware('dnd.restaurant.manager');

            Route::post('/meal/{meal_uuid}/quality', [\App\Http\Api\Modules\DnD\Restaurant\MealApi::class, 'setMealQuality'])
                ->name('api.dnd.restaurant.service.meal.quality')
                ->withoutMiddleware('dnd.restaurant.manager');
            Route::post('/meal/{meal_uuid}/plate', [\App\Http\Api\Modules\DnD\Restaurant\MealApi::class, 'plateMeal'])
                ->name('api.dnd.restaurant.service.meal.plate')
                ->withoutMiddleware('dnd.restaurant.manager');
            Route::post('/plate/{plate_uuid}/deliver', [\App\Http\Api\Modules\DnD\Restaurant\OrderApi::class, 'deliverPlate'])
                ->name('api.dnd.restaurant.service.plate.deliver')
                ->withoutMiddleware('dnd.restaurant.manager');
            Route::post('/plate/{plate_uuid}/scrap', [\App\Http\Api\Modules\DnD\Restaurant\MealApi::class, 'scrapPlate'])
                ->name('api.dnd.restaurant.service.plate.scrap');

            Route::post('/order', [\App\Http\Api\Modules\DnD\Restaurant\OrderApi::class, 'placeOrder'])
                ->name('api.dnd.restaurant.service.order.place')
                ->withoutMiddleware('dnd.restaurant.manager');
            Route::post('/order/{order_uuid}/consume', [\App\Http\Api\Modules\DnD\Restaurant\OrderApi::class, 'consumeOrder'])
                ->name('api.dnd.restaurant.service.order.consume');
            Route::post('/order/{order_uuid}/edit', [\App\Http\Api\Modules\DnD\Restaurant\OrderApi::class, 'editOrder'])
                ->name('api.dnd.restaurant.service.order.edit')
                ->withoutMiddleware('dnd.restaurant.manager');
            Route::post('/order/{order_uuid}/auto-order', [\App\Http\Api\Modules\DnD\Restaurant\OrderApi::class, 'settleAutoOrder'])
                ->name('api.dnd.restaurant.service.order.auto-order')
                ->withoutMiddleware('dnd.restaurant.manager');
            Route::post('/order/{order_uuid}/adjust', [\App\Http\Api\Modules\DnD\Restaurant\OrderApi::class, 'adjustOrder'])
                ->name('api.dnd.restaurant.service.order.adjust');
            Route::post('/order/{order_uuid}/item/{item_uuid}/consume', [\App\Http\Api\Modules\DnD\Restaurant\OrderApi::class, 'consumeOrderItem'])
                ->name('api.dnd.restaurant.service.order.item.consume');
            Route::post('/order/{order_uuid}/reorder', [\App\Http\Api\Modules\DnD\Restaurant\OrderApi::class, 'reorder'])
                ->name('api.dnd.restaurant.service.order.reorder')
                ->withoutMiddleware('dnd.restaurant.manager');
            Route::get('/order/{order_uuid}/bill', [\App\Http\Api\Modules\DnD\Restaurant\OrderApi::class, 'showBill'])
                ->name('api.dnd.restaurant.service.order.bill.show')
                ->withoutMiddleware('dnd.restaurant.manager');
            Route::post('/order/{order_uuid}/bill', [\App\Http\Api\Modules\DnD\Restaurant\OrderApi::class, 'requestBill'])
                ->name('api.dnd.restaurant.service.order.bill');
            Route::post('/order/{order_uuid}/take-bill', [\App\Http\Api\Modules\DnD\Restaurant\OrderApi::class, 'takeBill'])
                ->name('api.dnd.restaurant.service.order.take-bill')
                ->withoutMiddleware('dnd.restaurant.manager');
            Route::post('/order/{order_uuid}/settle-bill', [\App\Http\Api\Modules\DnD\Restaurant\OrderApi::class, 'settleBill'])
                ->name('api.dnd.restaurant.service.order.settle-bill')
                ->withoutMiddleware('dnd.restaurant.manager');
            Route::post('/order/{order_uuid}/finish', [\App\Http\Api\Modules\DnD\Restaurant\OrderApi::class, 'finishOrder'])
                ->name('api.dnd.restaurant.service.order.finish');
            Route::post('/order/{order_uuid}/cancel', [\App\Http\Api\Modules\DnD\Restaurant\OrderApi::class, 'cancelOrder'])
                ->name('api.dnd.restaurant.service.order.cancel')
                ->withoutMiddleware('dnd.restaurant.manager');

            Route::post('/sale/{recipe_uuid}', [\App\Http\Api\Modules\DnD\Restaurant\ServiceApi::class, 'setSale'])
                ->name('api.dnd.restaurant.service.sale.set');
            Route::post('/sale/{recipe_uuid}/remove', [\App\Http\Api\Modules\DnD\Restaurant\ServiceApi::class, 'removeSale'])
                ->name('api.dnd.restaurant.service.sale.remove');

            Route::post('/ingredient/{ingredient_uuid}/add', [\App\Http\Api\Modules\DnD\Restaurant\ServiceApi::class, 'addIngredient'])
                ->name('api.dnd.restaurant.service.ingredient.add');

            Route::post('/work/{work_uuid}/prioritize', [\App\Http\Api\Modules\DnD\Restaurant\WorkApi::class, 'prioritizeWork'])
                ->name('api.dnd.restaurant.service.work.prioritize')
                ->withoutMiddleware('dnd.restaurant.manager');
            Route::post('/conversion/{conversion_uuid}/queue', [\App\Http\Api\Modules\DnD\Restaurant\WorkApi::class, 'queueConversion'])
                ->name('api.dnd.restaurant.service.conversion.queue')
                ->withoutMiddleware('dnd.restaurant.manager');
            Route::post('/work/{work_uuid}/cancel', [\App\Http\Api\Modules\DnD\Restaurant\WorkApi::class, 'cancelConversion'])
                ->name('api.dnd.restaurant.service.conversion.cancel');
            Route::post('/boost/{boost_uuid}/activate', [\App\Http\Api\Modules\DnD\Restaurant\WorkApi::class, 'activateBoost'])
                ->name('api.dnd.restaurant.service.boost.activate');
            Route::post('/boost/active/{active_boost_uuid}/cancel', [\App\Http\Api\Modules\DnD\Restaurant\WorkApi::class, 'cancelBoost'])
                ->name('api.dnd.restaurant.service.boost.cancel');
            Route::post('/table/{table_uuid}/waiter', [\App\Http\Api\Modules\DnD\Restaurant\WorkApi::class, 'assignWaiter'])
                ->name('api.dnd.restaurant.service.table.waiter')
                ->withoutMiddleware('dnd.restaurant.manager');
            Route::post('/table/{table_uuid}/clean', [\App\Http\Api\Modules\DnD\Restaurant\WorkApi::class, 'cleanTable'])
                ->name('api.dnd.restaurant.service.table.clean')
                ->withoutMiddleware('dnd.restaurant.manager');
            Route::post('/employee/{employee_uuid}/assign', [\App\Http\Api\Modules\DnD\Restaurant\WorkApi::class, 'assignEmployee'])
                ->name('api.dnd.restaurant.service.employee.assign')
                ->withoutMiddleware('dnd.restaurant.manager');

            Route::post('/equipment/clean-all', [\App\Http\Api\Modules\DnD\Restaurant\WorkApi::class, 'cleanAllEquipment'])
                ->name('api.dnd.restaurant.service.equipment.clean-all')
                ->withoutMiddleware('dnd.restaurant.manager');
            Route::post('/equipment/{equipment_uuid}/clean', [\App\Http\Api\Modules\DnD\Restaurant\WorkApi::class, 'cleanEquipment'])
                ->name('api.dnd.restaurant.service.equipment.clean')
                ->withoutMiddleware('dnd.restaurant.manager');
            Route::post('/equipment/{equipment_uuid}/prioritize', [\App\Http\Api\Modules\DnD\Restaurant\WorkApi::class, 'prioritizeCleaning'])
                ->name('api.dnd.restaurant.service.equipment.prioritize')
                ->withoutMiddleware('dnd.restaurant.manager');
        });

        Route::prefix('/{restaurant_uuid}/floor')->group(function() {
            Route::get('/', [\App\Http\Api\Modules\DnD\Restaurant\FloorApi::class, 'getFloor'])
                ->name('api.dnd.restaurant.floor.get')
                ->withoutMiddleware('dnd.restaurant.manager');

            Route::post('/room/create', [\App\Http\Api\Modules\DnD\Restaurant\FloorApi::class, 'createRoom'])
                ->name('api.dnd.restaurant.floor.room.create');
            Route::post('/room/reorder', [\App\Http\Api\Modules\DnD\Restaurant\FloorApi::class, 'reorderRooms'])
                ->name('api.dnd.restaurant.floor.room.reorder');
            Route::post('/room/{room_uuid}/delete', [\App\Http\Api\Modules\DnD\Restaurant\FloorApi::class, 'deleteRoom'])
                ->name('api.dnd.restaurant.floor.room.delete');

            Route::post('/table/create', [\App\Http\Api\Modules\DnD\Restaurant\FloorApi::class, 'createTable'])
                ->name('api.dnd.restaurant.floor.table.create');
            Route::post('/table/{table_uuid}/edit', [\App\Http\Api\Modules\DnD\Restaurant\FloorApi::class, 'editTable'])
                ->name('api.dnd.restaurant.floor.table.edit');
            Route::post('/table/{table_uuid}/move', [\App\Http\Api\Modules\DnD\Restaurant\FloorApi::class, 'moveTable'])
                ->name('api.dnd.restaurant.floor.table.move');
            Route::post('/table/{table_uuid}/delete', [\App\Http\Api\Modules\DnD\Restaurant\FloorApi::class, 'deleteTable'])
                ->name('api.dnd.restaurant.floor.table.delete');

            Route::post('/employee/create', [\App\Http\Api\Modules\DnD\Restaurant\EmployeeApi::class, 'createEmployee'])
                ->name('api.dnd.restaurant.floor.employee.create');
            Route::post('/employee/{employee_uuid}/edit', [\App\Http\Api\Modules\DnD\Restaurant\EmployeeApi::class, 'editEmployee'])
                ->name('api.dnd.restaurant.floor.employee.edit');
            Route::post('/employee/{employee_uuid}/delete', [\App\Http\Api\Modules\DnD\Restaurant\EmployeeApi::class, 'deleteEmployee'])
                ->name('api.dnd.restaurant.floor.employee.delete');

            Route::post('/player/invite', [\App\Http\Api\Modules\DnD\Restaurant\PlayerApi::class, 'invitePlayer'])
                ->name('api.dnd.restaurant.floor.player.invite');
            Route::post('/player/{user_uuid}/remove', [\App\Http\Api\Modules\DnD\Restaurant\PlayerApi::class, 'removePlayer'])
                ->name('api.dnd.restaurant.floor.player.remove');

            Route::post('/boost/create', [\App\Http\Api\Modules\DnD\Restaurant\BoostApi::class, 'createBoost'])
                ->name('api.dnd.restaurant.floor.boost.create');
            Route::post('/boost/{boost_uuid}/edit', [\App\Http\Api\Modules\DnD\Restaurant\BoostApi::class, 'editBoost'])
                ->name('api.dnd.restaurant.floor.boost.edit');
            Route::post('/boost/{boost_uuid}/delete', [\App\Http\Api\Modules\DnD\Restaurant\BoostApi::class, 'deleteBoost'])
                ->name('api.dnd.restaurant.floor.boost.delete');

            Route::post('/customer/create', [\App\Http\Api\Modules\DnD\Restaurant\CustomerApi::class, 'createCustomer'])
                ->name('api.dnd.restaurant.floor.customer.create');
            Route::post('/customer/{customer_uuid}/edit', [\App\Http\Api\Modules\DnD\Restaurant\CustomerApi::class, 'editCustomer'])
                ->name('api.dnd.restaurant.floor.customer.edit');
            Route::post('/customer/{customer_uuid}/describe', [\App\Http\Api\Modules\DnD\Restaurant\CustomerApi::class, 'describeCustomer'])
                ->name('api.dnd.restaurant.floor.customer.describe')
                ->withoutMiddleware('dnd.restaurant.manager');
            Route::post('/customer/{customer_uuid}/seat', [\App\Http\Api\Modules\DnD\Restaurant\CustomerApi::class, 'seatCustomer'])
                ->name('api.dnd.restaurant.floor.customer.seat')
                ->withoutMiddleware('dnd.restaurant.manager');
            Route::post('/customer/{customer_uuid}/leave', [\App\Http\Api\Modules\DnD\Restaurant\CustomerApi::class, 'sendOffGroup'])
                ->name('api.dnd.restaurant.floor.customer.leave');
            Route::post('/customer/dismiss', [\App\Http\Api\Modules\DnD\Restaurant\CustomerApi::class, 'dismissCustomers'])
                ->name('api.dnd.restaurant.floor.customer.dismiss')
                ->withoutMiddleware('dnd.restaurant.manager');
            Route::post('/customer/{customer_uuid}/visit', [\App\Http\Api\Modules\DnD\Restaurant\CustomerApi::class, 'editVisit'])
                ->name('api.dnd.restaurant.floor.customer.visit');
            Route::post('/customer/{customer_uuid}/entrance', [\App\Http\Api\Modules\DnD\Restaurant\CustomerApi::class, 'moveToEntrance'])
                ->name('api.dnd.restaurant.floor.customer.entrance');
            Route::post('/customer/{customer_uuid}/delete', [\App\Http\Api\Modules\DnD\Restaurant\CustomerApi::class, 'deleteCustomer'])
                ->name('api.dnd.restaurant.floor.customer.delete');

            Route::post('/guestgroup/{group_uuid}/add', [\App\Http\Api\Modules\DnD\Restaurant\CustomerApi::class, 'addGuestGroup'])
                ->name('api.dnd.restaurant.floor.guestgroup.add');
            Route::post('/guestgroup/{group_uuid}/arrival', [\App\Http\Api\Modules\DnD\Restaurant\CustomerApi::class, 'setGuestGroupArrival'])
                ->name('api.dnd.restaurant.floor.guestgroup.arrival');
            Route::post('/guestgroup/{group_uuid}/strike', [\App\Http\Api\Modules\DnD\Restaurant\CustomerApi::class, 'strikeGuestGroup'])
                ->name('api.dnd.restaurant.floor.guestgroup.strike');
            Route::post('/guestgroup/{group_uuid}/seat', [\App\Http\Api\Modules\DnD\Restaurant\CustomerApi::class, 'seatParty'])
                ->name('api.dnd.restaurant.floor.guestgroup.seat')
                ->withoutMiddleware('dnd.restaurant.manager');
        });

        Route::prefix('/{restaurant_uuid}/guestlist')->group(function() {
            Route::get('/', [\App\Http\Api\Modules\DnD\Restaurant\GuestlistApi::class, 'getGuestlist'])
                ->name('api.dnd.restaurant.guestlist.get');

            Route::post('/group/create', [\App\Http\Api\Modules\DnD\Restaurant\GuestlistApi::class, 'createGroup'])
                ->name('api.dnd.restaurant.guestlist.group.create');
            Route::post('/group/{group_uuid}/edit', [\App\Http\Api\Modules\DnD\Restaurant\GuestlistApi::class, 'editGroup'])
                ->name('api.dnd.restaurant.guestlist.group.edit');
            Route::post('/group/{group_uuid}/delete', [\App\Http\Api\Modules\DnD\Restaurant\GuestlistApi::class, 'deleteGroup'])
                ->name('api.dnd.restaurant.guestlist.group.delete');
            Route::post('/guest/add', [\App\Http\Api\Modules\DnD\Restaurant\GuestlistApi::class, 'addGuest'])
                ->name('api.dnd.restaurant.guestlist.guest.add');
            Route::post('/guest/{guest_uuid}/move', [\App\Http\Api\Modules\DnD\Restaurant\GuestlistApi::class, 'moveGuest'])
                ->name('api.dnd.restaurant.guestlist.guest.move');
            Route::post('/preset/create', [\App\Http\Api\Modules\DnD\Restaurant\GuestlistApi::class, 'createPreset'])
                ->name('api.dnd.restaurant.guestlist.preset.create');
            Route::post('/preset/{preset_uuid}/edit', [\App\Http\Api\Modules\DnD\Restaurant\GuestlistApi::class, 'editPreset'])
                ->name('api.dnd.restaurant.guestlist.preset.edit');
            Route::post('/preset/{preset_uuid}/delete', [\App\Http\Api\Modules\DnD\Restaurant\GuestlistApi::class, 'deletePreset'])
                ->name('api.dnd.restaurant.guestlist.preset.delete');
            Route::post('/guest/{guest_uuid}/edit', [\App\Http\Api\Modules\DnD\Restaurant\GuestlistApi::class, 'editGuest'])
                ->name('api.dnd.restaurant.guestlist.guest.edit');
            Route::post('/guest/{guest_uuid}/delete', [\App\Http\Api\Modules\DnD\Restaurant\GuestlistApi::class, 'deleteGuest'])
                ->name('api.dnd.restaurant.guestlist.guest.delete');
            Route::post('/fill/suggest', [\App\Http\Api\Modules\DnD\Restaurant\GuestlistApi::class, 'suggestFill'])
                ->name('api.dnd.restaurant.guestlist.fill.suggest');
            Route::post('/fill', [\App\Http\Api\Modules\DnD\Restaurant\GuestlistApi::class, 'fillDay'])
                ->name('api.dnd.restaurant.guestlist.fill');
        });

        Route::prefix('/{restaurant_uuid}/finances')->group(function() {
            Route::get('/', [\App\Http\Api\Modules\DnD\Restaurant\FinanceApi::class, 'getTransactions'])
                ->name('api.dnd.restaurant.finances.get')
                ->withoutMiddleware('dnd.restaurant.manager');
            Route::post('/create', [\App\Http\Api\Modules\DnD\Restaurant\FinanceApi::class, 'createTransaction'])
                ->name('api.dnd.restaurant.finances.create')
                ->withoutMiddleware('dnd.restaurant.manager');
            Route::get('/overview', [\App\Http\Api\Modules\DnD\Restaurant\FinanceApi::class, 'getOverview'])
                ->name('api.dnd.restaurant.finances.overview')
                ->withoutMiddleware('dnd.restaurant.manager');
            Route::get('/supply', [\App\Http\Api\Modules\DnD\Restaurant\SupplyOrderApi::class, 'getOrders'])
                ->name('api.dnd.restaurant.finances.supply.get');
            Route::post('/supply/create', [\App\Http\Api\Modules\DnD\Restaurant\SupplyOrderApi::class, 'createOrder'])
                ->name('api.dnd.restaurant.finances.supply.create');
            Route::post('/supply/{order_uuid}/delete', [\App\Http\Api\Modules\DnD\Restaurant\SupplyOrderApi::class, 'deleteOrder'])
                ->name('api.dnd.restaurant.finances.supply.delete');
            Route::get('/{transaction_uuid}', [\App\Http\Api\Modules\DnD\Restaurant\FinanceApi::class, 'getTransaction'])
                ->name('api.dnd.restaurant.finances.transaction')
                ->withoutMiddleware('dnd.restaurant.manager');
        });

        Route::prefix('/{restaurant_uuid}/inventory')->group(function() {
            Route::get('/', [\App\Http\Api\Modules\DnD\Restaurant\InventoryApi::class, 'getInventory'])
                ->name('api.dnd.restaurant.inventory.get')
                ->withoutMiddleware('dnd.restaurant.manager');
            Route::post('/transfer', [\App\Http\Api\Modules\DnD\Restaurant\InventoryApi::class, 'transferItem'])
                ->name('api.dnd.restaurant.inventory.transfer')
                ->withoutMiddleware('dnd.restaurant.manager');
            Route::post('/advance-day', [\App\Http\Api\Modules\DnD\Restaurant\InventoryApi::class, 'advanceDay'])
                ->name('api.dnd.restaurant.inventory.advance-day');

            Route::post('/storage/create', [\App\Http\Api\Modules\DnD\Restaurant\InventoryApi::class, 'createStorage'])
                ->name('api.dnd.restaurant.inventory.storage.create');
            Route::post('/storage/reorder', [\App\Http\Api\Modules\DnD\Restaurant\InventoryApi::class, 'reorderStorages'])
                ->name('api.dnd.restaurant.inventory.storage.reorder');
            Route::post('/storage/{storage_uuid}/edit', [\App\Http\Api\Modules\DnD\Restaurant\InventoryApi::class, 'editStorage'])
                ->name('api.dnd.restaurant.inventory.storage.edit');
            Route::post('/storage/{storage_uuid}/delete', [\App\Http\Api\Modules\DnD\Restaurant\InventoryApi::class, 'deleteStorage'])
                ->name('api.dnd.restaurant.inventory.storage.delete');

            Route::post('/ingredient/create', [\App\Http\Api\Modules\DnD\Restaurant\ItemTypeApi::class, 'createIngredient'])
                ->name('api.dnd.restaurant.inventory.ingredient.create');
            Route::post('/ingredient/{ingredient_uuid}/edit', [\App\Http\Api\Modules\DnD\Restaurant\ItemTypeApi::class, 'editIngredient'])
                ->name('api.dnd.restaurant.inventory.ingredient.edit');
            Route::post('/ingredient/{ingredient_uuid}/delete', [\App\Http\Api\Modules\DnD\Restaurant\ItemTypeApi::class, 'deleteIngredient'])
                ->name('api.dnd.restaurant.inventory.ingredient.delete');

            Route::post('/equipment/create', [\App\Http\Api\Modules\DnD\Restaurant\ItemTypeApi::class, 'createEquipment'])
                ->name('api.dnd.restaurant.inventory.equipment.create');
            Route::post('/equipment/{equipment_uuid}/edit', [\App\Http\Api\Modules\DnD\Restaurant\ItemTypeApi::class, 'editEquipment'])
                ->name('api.dnd.restaurant.inventory.equipment.edit');
            Route::post('/equipment/{equipment_uuid}/delete', [\App\Http\Api\Modules\DnD\Restaurant\ItemTypeApi::class, 'deleteEquipment'])
                ->name('api.dnd.restaurant.inventory.equipment.delete');
            Route::post('/cooker/create', [\App\Http\Api\Modules\DnD\Restaurant\ItemTypeApi::class, 'createCooker'])
                ->name('api.dnd.restaurant.inventory.cooker.create');
            Route::post('/cooker/{cooker_uuid}/edit', [\App\Http\Api\Modules\DnD\Restaurant\ItemTypeApi::class, 'editCooker'])
                ->name('api.dnd.restaurant.inventory.cooker.edit');
            Route::post('/cooker/{cooker_uuid}/delete', [\App\Http\Api\Modules\DnD\Restaurant\ItemTypeApi::class, 'deleteCooker'])
                ->name('api.dnd.restaurant.inventory.cooker.delete');
            Route::post('/equipment/{equipment_uuid}/owned',[\App\Http\Api\Modules\DnD\Restaurant\InventoryApi::class, 'adjustOwnedEquipment'])
                ->name('api.dnd.restaurant.inventory.equipment.owned');

            Route::post('/recipe/create', [\App\Http\Api\Modules\DnD\Restaurant\RecipeApi::class, 'createRecipe'])
                ->name('api.dnd.restaurant.inventory.recipe.create');
            Route::post('/recipe/{recipe_uuid}/edit', [\App\Http\Api\Modules\DnD\Restaurant\RecipeApi::class, 'editRecipe'])
                ->name('api.dnd.restaurant.inventory.recipe.edit');
            Route::post('/recipe/{recipe_uuid}/delete', [\App\Http\Api\Modules\DnD\Restaurant\RecipeApi::class, 'deleteRecipe'])
                ->name('api.dnd.restaurant.inventory.recipe.delete');

            Route::post('/menu/recipes', [\App\Http\Api\Modules\DnD\Restaurant\MenuApi::class, 'setRecipes'])
                ->name('api.dnd.restaurant.inventory.menu.recipes')
                ->withoutMiddleware('dnd.restaurant.manager');
            Route::post('/menu/preset/create', [\App\Http\Api\Modules\DnD\Restaurant\MenuApi::class, 'createPreset'])
                ->name('api.dnd.restaurant.inventory.menu.preset.create')
                ->withoutMiddleware('dnd.restaurant.manager');
            Route::post('/menu/preset/{preset_uuid}/update', [\App\Http\Api\Modules\DnD\Restaurant\MenuApi::class, 'updatePreset'])
                ->name('api.dnd.restaurant.inventory.menu.preset.update')
                ->withoutMiddleware('dnd.restaurant.manager');
            Route::post('/menu/preset/{preset_uuid}/load', [\App\Http\Api\Modules\DnD\Restaurant\MenuApi::class, 'loadPreset'])
                ->name('api.dnd.restaurant.inventory.menu.preset.load')
                ->withoutMiddleware('dnd.restaurant.manager');

            Route::post('/conversion/create', [\App\Http\Api\Modules\DnD\Restaurant\ConversionApi::class, 'createConversion'])
                ->name('api.dnd.restaurant.inventory.conversion.create');
            Route::post('/conversion/{conversion_uuid}/edit', [\App\Http\Api\Modules\DnD\Restaurant\ConversionApi::class, 'editConversion'])
                ->name('api.dnd.restaurant.inventory.conversion.edit');
            Route::post('/conversion/{conversion_uuid}/delete', [\App\Http\Api\Modules\DnD\Restaurant\ConversionApi::class, 'deleteConversion'])
                ->name('api.dnd.restaurant.inventory.conversion.delete');
            Route::post('/conversion/{conversion_uuid}/convert', [\App\Http\Api\Modules\DnD\Restaurant\ConversionApi::class, 'convert'])
                ->name('api.dnd.restaurant.inventory.conversion.convert')
                ->withoutMiddleware('dnd.restaurant.manager');
        });
    });


//| PKSanc

Route::prefix('/pksanc')
    ->middleware('auth:sanctum')
    ->group(function() {
        Route::prefix('/deposit')->group(function() {
            Route::prefix('/staging')->group(function() {
                Route::post('/', [\App\Http\Api\Modules\PKSanc\DepositApi::class, 'stageDepositAttempt'])
                    ->name('api.pksanc.deposit.stage.attempt');

                Route::prefix('/{staging_uuid}')->group(function() {
                    Route::post('/confirm', [\App\Http\Api\Modules\PKSanc\DepositApi::class, 'confirmDeposit'])
                        ->name('api.pksanc.deposit.stage.confirm');
                });
            });
        });

        Route::post('/romhacks/add', [\App\Http\Api\Modules\PKSanc\ContributionApi::class, 'addRomhack'])
            ->name('api.pksanc.games.romhacks.add');

        Route::prefix('/pokedex')->group(function() {
            Route::post('/mark', [\App\Http\Api\Modules\PKSanc\PokedexApi::class, 'setPokedexMarking'])
                ->name('api.pksanc.pokedex.mark');

            Route::post('/unmark', [\App\Http\Api\Modules\PKSanc\PokedexApi::class, 'removePokedexMarking'])
                ->name('api.pksanc.pokedex.unmark');
        });
    });

//| DnD Timeline

Route::prefix('/dnd/timeline')
    ->middleware(['auth:sanctum', 'auth.permission:dnd_timeline.access'])
    ->group(function() {
        Route::post('/create', [\App\Http\Api\Modules\DnD\Timeline\TimelineApi::class, 'createTimeline'])
            ->name('api.dnd.timeline.create');

        Route::prefix('/{timeline_uuid}')->group(function() {
            Route::get('/', [\App\Http\Api\Modules\DnD\Timeline\ItemApi::class, 'getItems'])
                ->name('api.dnd.timeline.get');

            Route::post('/settings/edit', [\App\Http\Api\Modules\DnD\Timeline\SettingsApi::class, 'editSettings'])
                ->name('api.dnd.timeline.settings.edit');

            Route::post('/preset/save', [\App\Http\Api\Modules\DnD\Timeline\PresetApi::class, 'savePreset'])
                ->name('api.dnd.timeline.preset.save');
            Route::post('/preset/{preset_uuid}/delete', [\App\Http\Api\Modules\DnD\Timeline\PresetApi::class, 'deletePreset'])
                ->name('api.dnd.timeline.preset.delete');

            Route::post('/category/{category_uuid}/edit', [\App\Http\Api\Modules\DnD\Timeline\CategoryApi::class, 'editCategory'])
                ->name('api.dnd.timeline.category.edit');
            Route::post('/category/{category_uuid}/delete', [\App\Http\Api\Modules\DnD\Timeline\CategoryApi::class, 'deleteCategory'])
                ->name('api.dnd.timeline.category.delete');

            Route::post('/item/create', [\App\Http\Api\Modules\DnD\Timeline\ItemApi::class, 'createItem'])
                ->name('api.dnd.timeline.item.create');
            Route::post('/item/{type}/{item_uuid}/edit', [\App\Http\Api\Modules\DnD\Timeline\ItemApi::class, 'editItem'])
                ->name('api.dnd.timeline.item.edit');
            Route::post('/item/{type}/{item_uuid}/delete', [\App\Http\Api\Modules\DnD\Timeline\ItemApi::class, 'deleteItem'])
                ->name('api.dnd.timeline.item.delete');
        });
    });
