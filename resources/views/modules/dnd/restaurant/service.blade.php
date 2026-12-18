@extends('layouts.main')

@section('htmlTitle', $restaurant->name)
@section('title', $restaurant->name)

@section('header')
    @vite([
        'resources/css/modules/dnd/restaurant/restaurant.css',
        'resources/ts/modules/dnd/restaurant/service.ts',
    ])
@stop

@section('onload_functions', 'init()')

@section('content')
    <div id="service"
         data-api-url="{{route('api.dnd.restaurant.floor.get', ['restaurant_uuid' => $restaurant->uuid])}}"
         data-service-url="{{route('api.dnd.restaurant.service.get', ['restaurant_uuid' => $restaurant->uuid])}}"
         data-management-url="{{route('dnd.restaurant.management', ['restaurant_uuid' => $restaurant->uuid])}}"
         data-player="{{$isPlayer ? 1 : 0}}">

        {{--| Top bar. Both sides share a width, so the title stays centred |--}}
        <div class="flex justify-between items-center mb-2">
            <a href="{{route('dnd.restaurant.management', ['restaurant_uuid' => $restaurant->uuid])}}" class="interactive w-80">&larr; Management</a>
            <h1 class="title">Service</h1>

            {{--| Service clock. The time can be typed in, or moved forward with the buttons |--}}
            <div class="w-80 flex flex-col items-end gap-0.5">
                <div class="flex items-center gap-2">
                    <small id="service-date" class="text-gray-500"></small>
                    <input id="service-time" type="time" class="underlined service-clock" title="Current time" onchange="setServiceTime(this.value)">
                </div>
                {{--| Players only control their employees, so the clock runs as whoever runs the service moves it |--}}
                @unless($isPlayer)
                    <div class="flex flex-wrap items-center justify-end gap-1">
                        @foreach([1 => '+1m', 5 => '+5m', 15 => '+15m', 60 => '+1h'] as $minutes => $label)
                            <button class="service-clock-step interactive" onclick="advanceTime({{$minutes}})" dusk="advance-{{$minutes}}">{{$label}}</button>
                        @endforeach
                        {{--| Skips to the closest event, or to one picked from the list of what happens next |--}}
                        <div class="relative flex items-center">
                            <button id="skip-next" class="service-clock-step interactive" onclick="skipToNext()" dusk="skip-next">Skip to</button>
                            <button id="skip-toggle" class="service-clock-step interactive" onclick="toggleSkipMenu()" title="Choose what to skip to" dusk="skip-toggle">&#9662;</button>
                            <ul id="skip-menu" class="skip-menu hidden" dusk="skip-menu"></ul>
                        </div>
                        <button class="interactive text-sm font-semibold ml-2" onclick="openEndServiceModal()" dusk="service-end">End service</button>
                    </div>
                @endunless
                <small class="text-gray-500">
                    Open {{substr($restaurant->opening_time, 0, 5)}} &ndash; {{substr($restaurant->closing_time, 0, 5)}}
                    &middot; shift total <span id="service-shift-total" class="font-semibold">0b</span>
                    &middot; reputation <span id="service-reputation" class="font-semibold" dusk="service-reputation"></span>
                </small>
            </div>
        </div>

        <div class="flex gap-3 items-start">

            {{--| Sidebar |--}}
            {{--| Players only see the conversions, which they queue while one of their employees works in prep, and |--}}
            {{--| have it collapsed until opened, as the floor and kitchen need the room during service |--}}
            <aside id="inventory-sidebar" class="inventory-sidebar {{$isPlayer ? 'collapsed' : ''}} rounded shadow border gray-border">
                <div class="flex items-center border-b">
                    <button class="inventory-sidebar-toggle interactive px-2" onclick="toggleSidebar()" title="Collapse / expand">
                        <span class="inventory-sidebar-toggle-icon">&laquo;</span>
                    </button>
                    <div class="inventory-sidebar-body flex flex-1">
                        <button class="inventory-tab active flex-1 py-2" data-tab="events" onclick="switchTab('events')" dusk="events-tab">Events</button>
                        @unless($isPlayer)
                            <button class="inventory-tab flex-1 py-2" data-tab="guestlist" onclick="switchTab('guestlist')" dusk="guestlist-tab">Guestlist</button>
                            <button class="inventory-tab flex-1 py-2" data-tab="customer" onclick="switchTab('customer')">Customers</button>
                            <button class="inventory-tab flex-1 py-2" data-tab="ingredient" onclick="switchTab('ingredient')">Ingredients</button>
                        @endunless
                        @if($isPlayer)
                            <button class="inventory-tab flex-1 py-2" data-tab="queue" onclick="switchTab('queue')" dusk="queue-tab">Queue</button>
                        @endif
                        <button class="inventory-tab flex-1 py-2" data-tab="conversion" onclick="switchTab('conversion')">Conversions</button>
                        @unless($isPlayer)
                            <button class="inventory-tab flex-1 py-2" data-tab="boost" onclick="switchTab('boost')">Boosts</button>
                            <button class="inventory-tab flex-1 py-2" data-tab="sale" onclick="switchTab('sale')">Sales</button>
                        @endunless
                    </div>
                </div>

                <div class="inventory-sidebar-body flex flex-col gap-2 p-2">
                    <input id="inventory-search" type="search" class="underlined w-full" placeholder="Search..." oninput="renderSidebar()">
                    <ul id="inventory-list" class="inventory-list"></ul>
                    @unless($isPlayer)
                        <button id="customer-create-button" class="interactive hidden text-sm" onclick="openCreateCustomerModal()" dusk="customer-create">+ New Customer</button>
                    @endunless
                </div>
            </aside>

            {{--| Floor |--}}
            <div class="service-floor flex-1 flex flex-col gap-2">

                {{--| Shown while players have picked seated customers, who leave unsatisfied once dismissed |--}}
                <div id="service-dismiss" class="hidden flex items-center justify-end gap-3 text-sm" dusk="service-dismiss">
                    <span id="service-dismiss-count"></span>
                    <button class="cancel_interactive px-3 py-1" dusk="dismiss-clear" onclick="clearDismissal()">Clear</button>
                    <button class="interactive px-3 py-1" dusk="dismiss-confirm" onclick="openDismissal()">Dismiss</button>
                </div>

                {{--| Entrance |--}}
                {{--| Hidden while nobody is waiting, which is always the case when the page loads |--}}
                <section id="service-entrance" class="inventory-storage inventory-general empty">
                    <div class="inventory-storage-header">
                        <span class="font-semibold">Entrance</span>
                    </div>
                    <div class="inventory-storage-items" data-items></div>
                </section>

                {{--| Rooms with their tables |--}}
                <div id="service-rooms" class="flex flex-col gap-2"></div>
                <p id="service-empty" class="hidden text-center text-gray-400 py-6">No tables yet</p>
            </div>

            {{--| Kitchen |--}}
            <aside class="service-kitchen rounded shadow border gray-border">
                <div class="service-kitchen-title">Kitchen</div>
                {{--| The boosts active now, with what they are on and how long they have left |--}}
                <div id="kitchen-boosts" class="kitchen-boosts hidden"></div>

                {{--| The areas sit side by side when there is room for it |--}}
                <div class="kitchen-areas">
                    {{--| Employees, dragged to the prep or cleaning area to work there, and back here to stop |--}}
                    <section id="kitchen-staff-area" class="kitchen-area kitchen-staff-area">
                        <h4 class="kitchen-area-title">Staff</h4>
                        <div id="kitchen-staff" class="kitchen-staff"></div>
                    </section>

                    <section id="kitchen-serving-area" class="kitchen-area">
                        <div class="flex justify-between items-center gap-2">
                            <h4 class="kitchen-area-title">Serving</h4>
                            {{--| Employees plating, helping the waiters carry plates and the cleaners clean tables |--}}
                            <div class="kitchen-area-staff" data-station-staff="serving" dusk="serving-staff"></div>
                            {{--| Swift mode plates faster by the plating skill instead of adding it to the quality |--}}
                            <button id="kitchen-swift" class="kitchen-swift hidden" type="button" dusk="swift-plating" onclick="toggleSwiftPlating()"
                                    title="Swift mode: plating skill speeds up plating instead of adding quality">Swift</button>
                        </div>
                        <div class="kitchen-total-progress hidden" data-station-progress="serving"><div></div></div>
                        {{--| What each employee in the serving area is helping with |--}}
                        <div id="kitchen-serving-help" class="kitchen-help hidden"></div>
                        <div id="kitchen-serving" class="kitchen-meal-list kitchen-drop-zone"></div>
                    </section>

                    {{--| The cookers only cook while someone works in the cooking area |--}}
                    <section id="kitchen-cooking-area" class="kitchen-area">
                        <div class="flex justify-between items-center gap-2">
                            <h4 class="kitchen-area-title">Cooking</h4>
                            <div class="kitchen-area-staff" data-station-staff="cooking"></div>
                        </div>
                        <div id="kitchen-cookers" class="kitchen-cookers"></div>
                    </section>

                    <section id="kitchen-prep-area" class="kitchen-area kitchen-work-area">
                        <div class="flex justify-between items-center gap-2">
                            <h4 class="kitchen-area-title">Preparation</h4>
                            <div class="kitchen-area-staff" data-station-staff="prep"></div>
                            {{--| Shown to players while one of their employees works in prep |--}}
                            <button id="kitchen-plan-meal" class="interactive text-xs" onclick="openPlanMealModal()" dusk="meal-plan">+ Plan meal</button>
                        </div>
                        <div class="kitchen-total-progress hidden" data-station-progress="prep"><div></div></div>
                        <div id="kitchen-preparation" class="kitchen-meal-list"></div>
                    </section>

                    {{--| Employees cleaning tables, whose duplicate icons are dragged onto an empty table to clean it |--}}
                    <section id="kitchen-table-cleaning-area" class="kitchen-area">
                        <h4 class="kitchen-area-title">Cleaning</h4>
                        <div class="kitchen-area-staff" data-station-staff="table_cleaning" dusk="table-cleaning-staff"></div>
                    </section>

                    <section id="kitchen-cleaning-area" class="kitchen-area kitchen-work-area">
                        <div class="flex justify-between items-center gap-2">
                            <h4 class="kitchen-area-title">Dishwashing</h4>
                            <div class="kitchen-area-staff" data-station-staff="cleaning"></div>
                            {{--| Shown to players while one of their employees cleans |--}}
                            <button id="kitchen-clean-all" class="interactive text-xs disabled:opacity-40" onclick="cleanAllEquipment()" dusk="clean-all">Clean all</button>
                        </div>
                        <div class="kitchen-total-progress hidden" data-station-progress="cleaning"><div></div></div>

                        <ul id="kitchen-equipment" class="kitchen-equipment"></ul>
                    </section>
                </div>
            </aside>
        </div>
    </div>

    {{--| Drop zone for unseating customers, pinned to the right edge of the viewport while a customer is dragged |--}}
    <div id="discard-edge">
        <img src="{{asset('img/icons/x.svg')}}" alt="" class="w-6 h-6">
        <span class="text-sm">Remove</span>
    </div>

    {{--| Notifications for what happens while the events are out of view |--}}
    <div id="event-notifications" class="event-notifications" dusk="event-notifications"></div>

    {{--| Templates |--}}
    <template id="event-notification-template">
        <div class="event-notification" dusk="event-notification">
            <button data-action="open" class="flex-1 text-left text-sm"><span data-field="label"></span></button>
            <button data-action="dismiss" class="interactive px-2" title="Dismiss">&times;</button>
        </div>
    </template>

    <template id="list-row-template">
        <li class="inventory-list-row">
            <div class="flex flex-col flex-1 min-w-0">
                <span data-field="name" class="truncate"></span>
                <small data-field="meta" class="text-gray-500 truncate"></small>
            </div>
            <button class="interactive px-2" data-action="add" title="Bring to the entrance">+</button>
        </li>
    </template>

    <template id="customer-chip-template">
        <div class="inventory-item service-customer" draggable="true">
            <span data-field="name" class="truncate"></span>
            <span data-group class="service-customer-group hidden"></span>
        </div>
    </template>

    <template id="room-template">
        <section class="service-room rounded shadow border gray-border">
            <div class="inventory-storage-header">
                <span data-field="name" class="font-semibold flex-1 truncate"></span>
                <span data-field="occupancy" class="text-sm"></span>
            </div>
            <div class="service-tables" data-tables></div>
        </section>
    </template>

    {{--| Clicking a table, outside its seats, opens its menu to take or look at orders |--}}
    <template id="table-template">
        <div class="service-table">
            <div class="flex items-center gap-2">
                <span data-field="name" class="font-semibold truncate flex-1"></span>
                <span data-field="occupancy" class="text-sm text-gray-500"></span>
                {{--| Shown while the table is clean, until a group is seated |--}}
                <span data-clean class="service-table-clean hidden" dusk="table-clean">Clean</span>
                {{--| The employee waiting the table, dropped on it from the staff |--}}
                <span class="service-table-waiter" data-waiter></span>
            </div>
            {{--| Each order of the table, with its status and a bar for how far along it is |--}}
            <div data-orders class="service-table-orders"></div>
            {{--| The job the waiter is on at the table, such as taking its order or bringing a plate |--}}
            <div data-waiter-job class="service-table-job hidden">
                <span data-field="job" class="truncate"></span>
                <div class="service-table-job-bar"><div data-waiter-job-fill></div></div>
            </div>
            {{--| The employee cleaning the table, and how long until they are done |--}}
            <div data-clean-job class="service-table-job service-table-cleaning hidden">
                <span data-field="job" class="truncate"></span>
                <div class="service-table-job-bar"><div data-clean-job-fill></div></div>
            </div>
            <div class="service-seats" data-seats></div>
        </div>
    </template>

    <template id="seat-template">
        <div class="service-seat">
            <span data-field="number" class="service-seat-number"></span>
        </div>
    </template>

    {{--| The colour of a meal shows its status: planned, prepped, cooking, done or spoiled |--}}
    <template id="meal-card-template">
        <div class="kitchen-meal">
            <span data-field="name" class="font-semibold truncate flex-1 min-w-0"></span>
            <span data-field="quality" class="kitchen-meal-quality"></span>
            <span data-field="needs" class="kitchen-meal-needs" title="Meals still to be put in"></span>
            <span data-field="timer" class="text-xs text-gray-500 whitespace-nowrap"></span>
            <div class="kitchen-meal-actions flex gap-2 text-xs whitespace-nowrap" data-actions></div>
        </div>
    </template>

    {{--| An employee, with their name and the task they are on below them |--}}
    <template id="employee-template">
        <div class="kitchen-employee" draggable="true">
            <div class="kitchen-employee-icon" data-field="initial"></div>
            <span data-field="name" class="kitchen-employee-name"></span>
            <small data-field="task" class="kitchen-employee-task"></small>
        </div>
    </template>

    <template id="cooker-slot-template">
        <div class="kitchen-cooker kitchen-drop-zone">
            <span data-field="name" class="text-sm font-semibold"></span>
            <div data-meal></div>
        </div>
    </template>

    {{--| Plan meal modal |--}}
    <x-modal id="meal-plan-modal">
        <h3 class="title py-1">Plan a meal</h3>
        <form id="meal-plan-form" class="flex flex-col gap-3 w-full" onsubmit="event.preventDefault(); planMeal()">
            <x-form.input-wrapper label_text="Recipe">
                <select id="meal-plan-recipe" class="underlined" required onchange="renderMealPlanVariants()"></select>
            </x-form.input-wrapper>
            {{-- Which variant of the recipe to prepare, when it has any --}}
            <div id="meal-plan-variant-field" class="contents">
                <x-form.input-wrapper label_text="Variant">
                    <select id="meal-plan-variant" name="recipe_uuid" class="underlined" required onchange="renderMealPlanChoices()"></select>
                </x-form.input-wrapper>
            </div>
            {{-- Which ingredient to use for each category the recipe takes --}}
            <div id="meal-plan-choices" class="contents"></div>
            <button type="submit" class="hidden"></button>
        </form>
        <template id="meal-plan-choice-template">
            <x-form.input-wrapper label_text="">
                <select class="underlined" required></select>
            </x-form.input-wrapper>
        </template>
        <x-slot:buttons>
            <button class="cancel_interactive px-5 py-2.5" onclick="closeModal('meal-plan-modal')">Cancel</button>
            <button class="interactive px-5 py-2.5" dusk="confirm" onclick="planMeal()">Plan</button>
        </x-slot:buttons>
    </x-modal>

    {{--| Which variants of its cooking equipment and which cooker modifier a meal uses, asked when it is put in a cooker |--}}
    <x-modal id="meal-cook-modal">
        <h3 class="title py-1">Cooking equipment</h3>
        <form id="meal-cook-form" class="flex flex-col gap-3 w-full" onsubmit="event.preventDefault(); confirmCook()">
            <div id="meal-cook-equipment" class="contents"></div>
            <button type="submit" class="hidden"></button>
        </form>
        <x-slot:buttons>
            <button class="cancel_interactive px-5 py-2.5" onclick="closeModal('meal-cook-modal')">Cancel</button>
            <button class="interactive px-5 py-2.5" dusk="meal-cook-confirm" onclick="confirmCook()">Cook</button>
        </x-slot:buttons>
    </x-modal>

    {{--| Meal menu, hovering over a meal in a cooker or being served, listing what can be done with it |--}}
    <div id="meal-menu" class="meal-menu hidden" role="menu">
        <small id="meal-menu-status" class="meal-menu-status"></small>
        <div id="meal-menu-options" class="flex flex-col"></div>
    </div>

    {{--| How well a meal turned out, asked for once it is done cooking or ready to serve |--}}
    <x-modal id="meal-quality-modal">
        <h3 id="meal-quality-title" class="title py-1"></h3>
        <form id="meal-quality-form" class="w-full" onsubmit="event.preventDefault(); saveQuality()">
            <x-form.input-wrapper label_text="Quality">
                <input id="meal-quality-input" type="number" name="quality" class="underlined" min="-9999" max="9999" step="1" required/>
            </x-form.input-wrapper>
            {{-- What the ingredients and boosts add to the quality entered --}}
            <p id="meal-quality-hint" class="text-sm text-center opacity-75"></p>
        </form>
        <x-slot:buttons>
            <button class="cancel_interactive px-5 py-2.5" onclick="putOffQuality()">Later</button>
            <button class="interactive px-5 py-2.5" dusk="meal-quality-save" onclick="saveQuality()">Save</button>
        </x-slot:buttons>
    </x-modal>

    {{--| Confirmation before wasting a meal's ingredients |--}}
    <x-modal id="meal-scrap-modal">
        <h3 class="title py-1">Scrap meal</h3>
        <p class="text-center">
            Are you sure you want to scrap <span id="meal-scrap-name" class="font-semibold"></span>?
        </p>
        <x-slot:buttons>
            <button class="cancel_interactive px-5 py-2.5" onclick="closeModal('meal-scrap-modal')">Keep</button>
            <button class="interactive px-5 py-2.5" onclick="confirmScrapMeal()">Scrap</button>
        </x-slot:buttons>
    </x-modal>

    {{--| Put a meal into another, plating the portions left over |--}}
    <x-modal id="meal-supply-modal">
        <h3 class="title py-1">Plate the leftovers?</h3>
        <p id="meal-supply-text" class="text-center"></p>
        <x-slot:buttons>
            <button class="cancel_interactive px-5 py-2.5" onclick="closeModal('meal-supply-modal')">Cancel</button>
            <button class="interactive px-5 py-2.5" dusk="confirm" onclick="confirmSupplyMeal()">Put in &amp; plate</button>
        </x-slot:buttons>
    </x-modal>

    {{--| Plate picking modal, where the plates of a stack to bring to a table are clicked |--}}
    <x-modal id="plate-pick-modal">
        <h3 class="title py-1">Which plates?</h3>
        <p id="plate-pick-text" class="text-center"></p>
        <div id="plate-pick-list" class="kitchen-plates w-full" dusk="plate-pick-list"></div>
        <x-slot:buttons>
            <button class="cancel_interactive px-5 py-2.5" onclick="closeModal('plate-pick-modal')">Cancel</button>
            <button id="plate-pick-confirm" class="interactive px-5 py-2.5" dusk="confirm" onclick="confirmPlatePick()">Bring</button>
        </x-slot:buttons>
    </x-modal>

    {{--| Grouping modal, where guests seated at a table with people on it are dragged into groups with orders of their own |--}}
    <x-modal id="grouping-modal">
        <h3 id="grouping-modal-title" class="title py-1">Seat guests</h3>
        <p class="text-center text-sm text-gray-500">Drag guests into a group. Each group orders for itself and counts against the satisfaction of the others</p>
        <div id="grouping-pool" class="grouping-pool w-full" dusk="grouping-pool"></div>
        <div id="grouping-groups" class="grouping-groups w-full" dusk="grouping-groups"></div>
        <x-slot:buttons>
            <button class="cancel_interactive px-5 py-2.5" dusk="grouping-cancel" onclick="closeModal('grouping-modal')">Cancel</button>
            <button class="interactive px-5 py-2.5" dusk="grouping-confirm" onclick="confirmGrouping()">Seat</button>
        </x-slot:buttons>
    </x-modal>

    {{--| Leaving modal, where the owner ticks which customers of a group leave the table |--}}
    <x-modal id="leaving-modal">
        <h3 id="leaving-modal-title" class="title py-1">Leaving</h3>
        <p class="text-center text-sm text-gray-500">Tick who of the group leaves</p>
        <div id="leaving-list" class="flex flex-col gap-1 w-full" dusk="leaving-list"></div>
        <x-slot:buttons>
            <button class="cancel_interactive px-5 py-2.5" dusk="leaving-cancel" onclick="stayLeaving()">Stay</button>
            <button class="interactive px-5 py-2.5" dusk="leaving-confirm" onclick="confirmLeaving()">Leave</button>
        </x-slot:buttons>
    </x-modal>

    {{--| Dismiss modal, which says what dismissing the picked customers costs |--}}
    <x-modal id="dismiss-modal">
        <h3 id="dismiss-modal-title" class="title py-1">Dismiss customers</h3>
        <p class="text-center text-sm text-gray-500">
            They leave at once and rate what they were served {{\App\Service\DnD\Restaurant\SatisfactionService::DISMISSED_PENALTY}} satisfaction lower
        </p>
        <x-slot:buttons>
            <button class="cancel_interactive px-5 py-2.5" dusk="dismiss-cancel" onclick="closeModal('dismiss-modal')">Cancel</button>
            <button class="interactive px-5 py-2.5" dusk="dismiss-modal-confirm" onclick="dismissCustomers()">Dismiss</button>
        </x-slot:buttons>
    </x-modal>

    {{--| Visit modal, where the owner changes when a group leaves and whether they stay on for another meal |--}}
    <x-modal id="visit-modal">
        <h3 id="visit-modal-title" class="title py-1">Visit</h3>
        <form id="visit-form" class="flex flex-col gap-3 w-full" onsubmit="event.preventDefault(); confirmVisit()">
            <x-form.input-wrapper label_text="Leaves at">
                <input id="visit-ends-at" type="time" name="ends_at" class="underlined" required dusk="visit-ends-at"/>
            </x-form.input-wrapper>
            <div id="visit-extends-field" class="contents">
                <x-form.input-wrapper label_text="Stays on for another meal">
                    <select id="visit-extends" name="extends" class="underlined" dusk="visit-extends">
                        <option value="">Up to them</option>
                        <option value="1">Yes</option>
                        <option value="0">No</option>
                    </select>
                </x-form.input-wrapper>
            </div>
            <button type="submit" class="hidden"></button>
        </form>
        <x-slot:buttons>
            <button class="cancel_interactive px-5 py-2.5" onclick="closeModal('visit-modal')">Cancel</button>
            <button class="interactive px-5 py-2.5" dusk="visit-confirm" onclick="confirmVisit()">Save</button>
        </x-slot:buttons>
    </x-modal>

    {{--| Customer description modal, where players note down what they know of a customer |--}}
    <x-modal id="customer-description-modal">
        <h3 id="customer-description-title" class="title py-1">Describe</h3>
        <form class="flex flex-col gap-3 w-full" onsubmit="event.preventDefault(); saveDescription()">
            <textarea id="customer-description" class="underlined" rows="5" maxlength="2000" placeholder="Description..." dusk="customer-description"></textarea>
        </form>
        <x-slot:buttons>
            <button class="cancel_interactive px-5 py-2.5" onclick="closeModal('customer-description-modal')">Cancel</button>
            <button class="interactive px-5 py-2.5" dusk="customer-description-save" onclick="saveDescription()">Save</button>
        </x-slot:buttons>
    </x-modal>

    {{--| Take order modal. Recipes picked on the left each add a portion to the order on the right, for one customer |--}}
    <x-modal id="order-modal">
        <h3 id="order-modal-title" class="title py-1">Take order</h3>
        <div class="order-columns w-full">
            <section id="order-menu-section" class="flex flex-col gap-1 min-w-0">
                <span class="kitchen-area-title">Recipes</span>
                {{-- Searches names, types and categories. Enter adds the first recipe found, escape clears the search --}}
                <label class="order-search">
                    <svg class="order-search-icon" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <circle cx="8.5" cy="8.5" r="5.5"/>
                        <path d="m13 13 4 4" stroke-linecap="round"/>
                    </svg>
                    <input id="order-recipe-search" type="search" placeholder="Search the menu..." autocomplete="off"
                           oninput="renderOrderRecipes()" onkeydown="handleOrderSearchKey(event)">
                </label>
                <ul id="order-recipes" class="order-list"></ul>
            </section>
            <section class="flex flex-col gap-1 min-w-0">
                {{-- What the customers' auto-orders leave to be settled, before the order can be placed --}}
                <div id="order-pending-section" class="hidden flex flex-col gap-1">
                    <span class="kitchen-area-title">Auto-orders</span>
                    <ul id="order-pending" class="order-list"></ul>
                </div>
                {{-- Orders of auto-ordering customers are looked over rather than composed, so the order and the menu to add to it stay closed until asked for --}}
                <button id="order-menu-toggle" type="button" class="interactive hidden self-start px-2 text-sm" onclick="toggleOrderMenu()">Show order</button>
                <div id="order-items-section" class="flex flex-col gap-1">
                    <span class="kitchen-area-title">Order</span>
                    <ul id="order-items" class="order-list"></ul>
                </div>
                <p class="text-right text-sm">Total: <span id="order-total" class="font-semibold"></span></p>
            </section>
        </div>
        {{--| How long the table may wait for its food before the service suffers |--}}
        <x-form.input-wrapper label_text="Expected wait (minutes)" cls="w-full">
            <input id="order-wait-offset" type="number" class="underlined" min="0" max="1440" step="1" required dusk="order-wait-offset"/>
        </x-form.input-wrapper>
        <x-slot:buttons>
            <button class="cancel_interactive px-5 py-2.5" dusk="order-cancel-taking" onclick="cancelOrderTaking()">Cancel</button>
            <button id="order-place" class="interactive px-5 py-2.5 disabled:opacity-40" dusk="order-place" onclick="placeOrder()">Place order</button>
        </x-slot:buttons>
    </x-modal>

    {{--| Order details, where portions are marked as eaten, a tip or discount is given, and the order is finished |--}}
    <x-modal id="order-details-modal">
        <h3 id="order-details-title" class="title py-1"></h3>
        <p id="order-details-status" class="text-center text-sm text-gray-500"></p>
        <ul id="order-details-items" class="w-full"></ul>
        {{--| Players see every order, while looking after them is up to whoever runs the service |--}}
        <div class="flex gap-3 w-full {{$isPlayer ? 'hidden' : ''}}">
            <x-form.input-wrapper label_text="Discount" cls="flex-1">
                <input id="order-discount" type="number" class="underlined" min="0" step="0.01" data-money/>
            </x-form.input-wrapper>
            <x-form.input-wrapper label_text="Tip" cls="flex-1">
                <input id="order-tip" type="number" class="underlined" min="0" step="0.01" data-money/>
            </x-form.input-wrapper>
        </div>
        <div class="order-details-totals w-full">
            <span>Items</span><span id="order-details-subtotal"></span>
            <span class="font-semibold">Total</span><span id="order-details-total" class="font-semibold"></span>
        </div>
        <x-slot:buttons>
            <button class="interactive px-5 py-2.5 {{$isPlayer ? 'hidden' : ''}}" dusk="order-cancel" onclick="openCancelOrderModal()">Cancel order</button>
            <button class="cancel_interactive px-5 py-2.5" onclick="closeModal('order-details-modal')">Close</button>
            <button id="order-edit" class="interactive px-5 py-2.5 {{$isPlayer ? 'hidden' : ''}}" dusk="order-edit" onclick="editOrder()">Edit</button>
            <button id="order-consume" class="interactive px-5 py-2.5 hidden" dusk="order-consume" onclick="consumeOrder()">All consumed</button>
            <button id="order-reorder" class="interactive px-5 py-2.5 hidden" dusk="order-reorder" onclick="reorder()">Order again</button>
            <button id="order-request-bill" class="interactive px-5 py-2.5 {{$isPlayer ? 'hidden' : ''}}" dusk="order-request-bill" onclick="requestBill()">Request bill</button>
            <button id="order-settle-bill" class="interactive px-5 py-2.5 hidden" dusk="order-settle-bill" onclick="settleBill()">Accept bill</button>
            <button class="interactive px-5 py-2.5 {{$isPlayer ? 'hidden' : ''}}" dusk="order-finish" onclick="finishOrder()">Finish order</button>
        </x-slot:buttons>
    </x-modal>

    {{--| Bill of a finished order, with how satisfied the table was, what each stage added and what was earned |--}}
    <x-modal id="order-bill-modal">
        <h3 id="order-bill-title" class="title py-1"></h3>
        <p id="order-bill-satisfaction" class="text-center text-sm text-gray-500"></p>
        <section class="flex flex-col gap-1 w-full">
            <span class="kitchen-area-title">Meals</span>
            <ul id="order-bill-items" class="w-full"></ul>
        </section>
        <section class="flex flex-col gap-1 w-full">
            <span class="kitchen-area-title">Service</span>
            <ul id="order-bill-service" class="w-full"></ul>
        </section>
        <div class="order-details-totals w-full">
            <span>Food</span><span id="order-bill-food"></span>
            <span>Tips</span><span id="order-bill-tip"></span>
            <span class="font-semibold">Total</span><span id="order-bill-total" class="font-semibold"></span>
        </div>
        <x-slot:buttons>
            <button class="interactive px-5 py-2.5" dusk="order-bill-close" onclick="closeModal('order-bill-modal')">Close</button>
        </x-slot:buttons>
    </x-modal>

    {{--| Confirmation before cancelling an order |--}}
    <x-modal id="order-cancel-modal">
        <h3 class="title py-1">Cancel order</h3>
        <p class="text-center">Are you sure you want to cancel this order?</p>
        <x-slot:buttons>
            <button class="cancel_interactive px-5 py-2.5" onclick="keepOrder()">Keep</button>
            <button class="interactive px-5 py-2.5" dusk="order-cancel-confirm" onclick="cancelOrder()">Cancel order</button>
        </x-slot:buttons>
    </x-modal>

    {{--| End service modal, listing what was sold and the profit made. Only whoever runs the service ends it |--}}
    @unless($isPlayer)
    <x-modal id="service-end-modal">
        <h3 class="title py-1">End service</h3>
        <p id="service-end-hours" class="text-center text-sm text-gray-500"></p>
        <ul id="service-end-items" class="w-full"></ul>
        <p class="w-full text-right">Profit: <span id="service-end-profit" class="font-semibold"></span></p>
        {{--| Moving on to the next day ages the stored ingredients, as the +1 day button on the inventory page does |--}}
        <label class="w-full flex items-center gap-2 text-sm">
            <input id="service-end-advance-day" type="checkbox" checked dusk="service-end-advance-day">
            Move on to the next day
        </label>
        <x-slot:buttons>
            <button class="cancel_interactive px-5 py-2.5" onclick="closeModal('service-end-modal')">Cancel</button>
            <button class="interactive px-5 py-2.5" dusk="service-end-confirm" onclick="endService()">End service</button>
        </x-slot:buttons>
    </x-modal>
    @endunless

    {{--| Adding an ingredient brought in during service to the pile |--}}
    {{--| Queue a conversion in the prep area |--}}
    <x-modal id="conversion-modal">
        <h3 id="conversion-modal-title" class="title py-1"></h3>
        <form id="conversion-form" class="w-full" onsubmit="event.preventDefault(); queueConversion()">
            <x-form.input-wrapper label_text="Amount">
                <input id="conversion-amount" type="number" name="amount" class="underlined" min="0.01" step="0.01" value="1" required/>
            </x-form.input-wrapper>
            <button type="submit" class="hidden"></button>
        </form>
        <x-slot:buttons>
            <button class="cancel_interactive px-5 py-2.5" onclick="closeModal('conversion-modal')">Cancel</button>
            <button class="interactive px-5 py-2.5" dusk="conversion-confirm" onclick="queueConversion()">Convert</button>
        </x-slot:buttons>
    </x-modal>

    <x-modal id="pile-modal">
        <h3 id="pile-modal-title" class="title py-1"></h3>
        <form id="pile-form" class="w-full" onsubmit="event.preventDefault(); addToPile()">
            <x-form.input-wrapper label_text="Amount">
                <input id="pile-amount" type="number" name="amount" class="underlined" min="0.01" step="0.01" value="1" required/>
            </x-form.input-wrapper>
        </form>
        <x-slot:buttons>
            <button class="cancel_interactive px-5 py-2.5" onclick="closeModal('pile-modal')">Cancel</button>
            <button class="interactive px-5 py-2.5" dusk="pile-confirm" onclick="addToPile()">Add</button>
        </x-slot:buttons>
    </x-modal>

    {{--| Putting a recipe on sale for this service, or taking it off sale |--}}
    <x-modal id="sale-modal">
        <h3 id="sale-modal-title" class="title py-1"></h3>
        <form id="sale-form" class="w-full" onsubmit="event.preventDefault(); saveSale()">
            <x-form.input-wrapper label_text="Price">
                <input id="sale-price" type="number" name="price" class="underlined" min="0" step="0.01" data-money required/>
            </x-form.input-wrapper>
        </form>
        <x-slot:buttons>
            <button id="sale-remove" class="interactive px-5 py-2.5 hidden" onclick="removeSale()">Remove sale</button>
            <button class="cancel_interactive px-5 py-2.5" onclick="closeModal('sale-modal')">Cancel</button>
            <button class="interactive px-5 py-2.5" dusk="sale-confirm" onclick="saveSale()">Save</button>
        </x-slot:buttons>
    </x-modal>

    {{--| Create customer modal |--}}
    <x-modal id="customer-create-modal">
        <h3 class="title py-1">New Customer</h3>
        <form id="customer-create-form" class="flex flex-col gap-3 w-full" onsubmit="event.preventDefault(); createCustomer()">
            <x-form.input-wrapper label_text="Name">
                <input type="text" name="name" class="underlined" maxlength="64" placeholder="Name..." required/>
            </x-form.input-wrapper>
            @include('modules.dnd.restaurant.snippits.customer-fields')
            <x-form.input-wrapper label_text="Description (optional)">
                <textarea name="description" class="underlined" rows="3"></textarea>
            </x-form.input-wrapper>
            <button type="submit" class="hidden"></button>
            {{-- A customer made during service has just walked in, so waits at the entrance --}}
            <input type="hidden" name="at_entrance" value="1"/>
        </form>
        <x-slot:buttons>
            <button class="cancel_interactive px-5 py-2.5" onclick="closeModal('customer-create-modal')">Cancel</button>
            <button class="interactive px-5 py-2.5" dusk="confirm" onclick="createCustomer()">Create</button>
        </x-slot:buttons>
    </x-modal>
@endsection
