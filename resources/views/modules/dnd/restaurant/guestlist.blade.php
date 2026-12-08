@extends('layouts.main')

@section('htmlTitle', $restaurant->name)
@section('title', $restaurant->name)

@section('header')
    @vite([
        'resources/css/modules/dnd/restaurant/restaurant.css',
        'resources/ts/modules/dnd/restaurant/guestlist.ts',
    ])
@stop

@section('onload_functions', 'init()')

@section('content')
    {{--| Top bar. Both sides share a width, so the title stays centred |--}}
    <div class="flex justify-between items-center mb-4">
        <a href="{{route('dnd.restaurant.management', ['restaurant_uuid' => $restaurant->uuid])}}" class="interactive w-64">&larr; Management</a>
        <h1 class="title">Guestlist</h1>
        <span class="w-64"></span>
    </div>

    {{--| The guestlist is per day, so this moves between the days of the restaurant's calendar |--}}
    <div class="grid grid-cols-[1fr_auto_1fr] items-center gap-3 mb-4">
        <div class="flex justify-start gap-3">
            <button class="interactive px-3 py-1 whitespace-nowrap" onclick="openModal('presets-modal')" dusk="presets-open">Presets</button>
            <button class="interactive px-3 py-1 whitespace-nowrap" onclick="openFillModal()" dusk="fill-open">Fill day</button>
        </div>
        <div class="flex items-center gap-3">
            <button class="interactive px-3 py-1" onclick="shiftDate(-1)" title="Previous day" dusk="date-previous">&larr;</button>
            <input type="date" id="guestlist-date" class="underlined w-48" onchange="showDate(this.value)" dusk="guestlist-date"/>
            <button class="interactive px-3 py-1" onclick="shiftDate(1)" title="Next day" dusk="date-next">&rarr;</button>
            <button class="interactive px-3 py-1" onclick="showToday()" dusk="date-today">Today</button>
        </div>
        <div class="flex justify-end gap-3">
            <button class="interactive px-3 py-1 whitespace-nowrap" onclick="createGroup()" dusk="group-create">+ New Group</button>
        </div>
    </div>

    <div id="guestlist" class="guest-board flex gap-4 items-stretch" data-api-url="{{route('api.dnd.restaurant.guestlist.get', ['restaurant_uuid' => $restaurant->uuid])}}" data-today="{{$restaurant->date->format('Y-m-d')}}" data-customer-url="{{route('api.dnd.restaurant.floor.customer.create', ['restaurant_uuid' => $restaurant->uuid])}}">

        {{--| Sidebar |--}}
        <aside class="guest-sidebar">
            <div class="guest-sidebar-body rounded shadow border gray-border">
                <div class="flex items-center gap-2 p-2 border-b">
                    <input id="customer-search" type="search" class="underlined flex-1 min-w-0" placeholder="Search customers..." oninput="renderSidebar()" autocomplete="off" dusk="customer-search"/>
                    <button class="interactive px-2 whitespace-nowrap" onclick="openCustomerModal()" title="New customer" dusk="customer-create">+ New</button>
                </div>
                <ul id="customer-list" class="guest-customer-list"></ul>
                <p id="customer-count" class="text-xs text-gray-400 text-center py-1 border-t"></p>
            </div>
        </aside>

        {{--| Main window |--}}
        <main id="guestlist-main" class="guest-main flex-1 min-w-0 flex flex-col gap-4 rounded shadow border gray-border p-4">
            {{--| Groups are containers, and guests outside of one are listed on their own, all ordered by phase |--}}
            <ul id="guestlist-entries" class="flex flex-col gap-4"></ul>

            {{--| Random guests are added from the saved presets. Each one arriving is a new customer |--}}
            <div class="flex items-center gap-3 mt-auto">
                <select id="random-preset" class="underlined flex-1" dusk="random-preset"></select>
                <select id="random-phase" class="underlined w-48" title="The phase of the day the guest is expected in" dusk="random-phase"></select>
                <button id="random-add" class="interactive px-3 py-1" onclick="addRandomGuest()" dusk="random-add">Add random guest</button>
            </div>
        </main>
    </div>

    <template id="customer-template">
        <li class="guest-customer">
            <span class="flex-1 min-w-0 truncate" data-field="name"></span>
            <button class="interactive px-2" data-action="add-customer" title="Add to the day" dusk="customer-add">+</button>
        </li>
    </template>

    <template id="group-template">
        <li class="guest-group rounded shadow border gray-border" dusk="group">
            <ul class="guest-list" data-field="guests"></ul>
            {{--| Moved into the last column of the first two lines of the group when it is shown |--}}
            <div class="hidden">
                <select class="underlined w-full" data-field="phase" title="The phase of the day the group is expected in" dusk="group-phase"></select>
                <button class="interactive px-3 py-1 w-full" data-action="delete-group" title="Delete the group, its guests stay on the day" dusk="group-delete">Delete</button>
            </div>
        </li>
    </template>

    <template id="guest-template">
        <li class="guest-row">
            <div class="flex flex-col min-w-0">
                <span class="font-semibold" data-field="name"></span>
                <span class="text-sm text-gray-500" data-field="order"></span>
            </div>
            <span class="flex-1"></span>
            {{--| Only shown for random guests |--}}
            <div class="hidden items-center gap-1" data-field="quantity-control" title="How many customers arrive together">
                <button class="interactive px-2 py-1" data-action="decrease-guest" dusk="guest-decrease">-</button>
                <span class="w-6 text-center" data-field="quantity" dusk="guest-quantity"></span>
                <button class="interactive px-2 py-1" data-action="increase-guest" dusk="guest-increase">+</button>
            </div>
            <button class="interactive px-3 py-1" data-action="edit-guest" dusk="guest-edit">Edit</button>
            <button class="interactive px-3 py-1" data-action="remove-guest" dusk="guest-remove">Remove</button>
            <div class="guest-slot">
                <select class="underlined w-full" data-field="phase" title="The phase of the day the guest is expected in" dusk="guest-phase"></select>
            </div>
        </li>
    </template>

    <template id="order-option-template">
        <li class="order-option">
            <div class="flex gap-3 items-end">
                <x-form.input-wrapper label_text="Order" cls="flex-1">
                    <select data-option="recipe_uuid" class="underlined"></select>
                </x-form.input-wrapper>
                <div class="w-40" data-field="criteria">
                    <x-form.input-wrapper label_text="Type">
                        <select data-option="type" class="underlined"></select>
                    </x-form.input-wrapper>
                </div>
                <div class="w-32" data-field="criteria">
                    <x-form.input-wrapper label_text="Budget (optional)">
                        <input type="number" data-option="budget" class="underlined" min="0" step="0.01" data-money title="The most this costs, tip included"/>
                    </x-form.input-wrapper>
                </div>
                <div class="w-28">
                    <x-form.input-wrapper label_text="Chance (%)">
                        <input type="number" data-option="chance" class="underlined" min="0" max="100" step="1" title="The chance the guest wants this, rolled when their order is placed"/>
                    </x-form.input-wrapper>
                </div>
                <button type="button" class="interactive px-3 py-1" data-action="remove-option" title="Remove option">&times;</button>
            </div>
            {{--| Comma separated lists, where a recipe has one of the categories and all of the tags and ingredients |--}}
            <div class="flex gap-3" data-field="criteria">
                <x-form.input-wrapper label_text="Categories" cls="flex-1">
                    <input type="text" data-option="categories" class="underlined" maxlength="255" placeholder="One of these categories..."/>
                </x-form.input-wrapper>
                <x-form.input-wrapper label_text="Tags" cls="flex-1">
                    <input type="text" data-option="tags" class="underlined" maxlength="255" placeholder="All of these tags..."/>
                </x-form.input-wrapper>
                <x-form.input-wrapper label_text="Ingredients" cls="flex-1">
                    <input type="text" data-option="ingredients" class="underlined" maxlength="255" placeholder="All of these ingredients..."/>
                </x-form.input-wrapper>
            </div>
            <div class="flex gap-3" data-field="criteria">
                <x-form.input-wrapper label_text="Forbidden categories" cls="flex-1">
                    <input type="text" data-option="forbidden_categories" class="underlined" maxlength="255" placeholder="None of these categories..."/>
                </x-form.input-wrapper>
                <x-form.input-wrapper label_text="Forbidden tags" cls="flex-1">
                    <input type="text" data-option="forbidden_tags" class="underlined" maxlength="255" placeholder="None of these tags..."/>
                </x-form.input-wrapper>
                <x-form.input-wrapper label_text="Forbidden ingredients" cls="flex-1">
                    <input type="text" data-option="forbidden_ingredients" class="underlined" maxlength="255" placeholder="None of these ingredients..."/>
                </x-form.input-wrapper>
            </div>
            {{--| What the order taker may swap what is ordered for, where only substitutes cost the service a point of quality |--}}
            <div class="grid grid-cols-3 gap-3">
                <label class="flex items-center justify-center gap-2" data-field="recipe" title="The order taker may pick a variant of the recipe instead, at no penalty">
                    <input type="checkbox" data-option="accepts_variants" class="w-4 h-4"/> Accepts variants
                </label>
                <label class="flex items-center justify-center gap-2" title="The order taker may suggest any recipe of the same category. Without a set recipe, a recipe of the same type that avoids what they refuse is ordered when nothing fits the criteria">
                    <input type="checkbox" data-option="accepts_substitutes" class="w-4 h-4"/> Accepts substitutes
                </label>
                <label class="flex items-center justify-center gap-2" data-field="criteria" title="They ask for a recipe that fits, which the order taker chooses">
                    <input type="checkbox" data-option="recommendation" class="w-4 h-4"/> Recommendation
                </label>
            </div>
        </li>
    </template>

    {{--| Create customer modal |--}}
    <x-modal id="customer-modal">
        <h3 class="title py-1">New Customer</h3>
        <form id="customer-form" class="flex flex-col gap-3 w-full" onsubmit="event.preventDefault(); saveCustomer()">
            <x-form.input-wrapper label_text="Name">
                <input type="text" name="name" class="underlined" maxlength="64" placeholder="Name..." required/>
            </x-form.input-wrapper>
            <x-form.input-wrapper label_text="Description (optional)">
                <textarea name="description" class="underlined" rows="3"></textarea>
            </x-form.input-wrapper>
            <button type="submit" class="hidden"></button>
        </form>
        <x-slot:buttons>
            <button class="cancel_interactive px-5 py-2.5" onclick="closeModal('customer-modal')">Cancel</button>
            <button class="interactive px-5 py-2.5" onclick="saveCustomer()">Create</button>
        </x-slot:buttons>
    </x-modal>

    {{--| Saved random guests |--}}
    <x-modal id="presets-modal">
        <div class="flex items-center gap-3 w-full" style="min-width:30em">
            <h3 class="title py-1 flex-1">Random guests</h3>
            <button class="interactive px-3 py-1" onclick="openPresetModal(null)" dusk="preset-create">+ New Random</button>
        </div>
        <ul id="guestlist-presets" class="guest-list w-full"></ul>
        <p id="guestlist-presets-empty" class="text-sm text-gray-500 hidden">No random guests saved yet</p>
        <x-slot:buttons>
            <button class="cancel_interactive px-5 py-2.5" onclick="closeModal('presets-modal')">Close</button>
        </x-slot:buttons>
    </x-modal>

    {{--| Fill day modal, where the range of customers per phase is picked |--}}
    <x-modal id="fill-modal">
        <h3 class="title py-1">Fill day</h3>
        <p class="text-sm text-gray-500">Random guests are added to each phase, between the minimum and maximum number of customers. The rarer a guest the less often they are picked, and customers of the same guest arrive in random groups</p>
        <form id="fill-form" class="flex flex-col gap-3 w-full" style="min-width:30em" onsubmit="event.preventDefault(); suggestFill()">
            @foreach(['opening' => 'Opening', 'morning' => 'Morning', 'lunch_rush' => 'Lunch rush', 'afternoon' => 'Afternoon'] as $phase => $label)
                <div class="flex gap-3 items-end">
                    <span class="flex-1 pb-1">{{$label}}</span>
                    <x-form.input-wrapper label_text="Min" cls="w-24">
                        <input type="number" name="{{$phase}}_min" class="underlined" min="0" max="100" step="1" value="0" required dusk="fill-{{$phase}}-min"/>
                    </x-form.input-wrapper>
                    <x-form.input-wrapper label_text="Max" cls="w-24">
                        <input type="number" name="{{$phase}}_max" class="underlined" min="0" max="100" step="1" value="0" required dusk="fill-{{$phase}}-max"/>
                    </x-form.input-wrapper>
                </div>

            @endforeach
            <button type="submit" class="hidden"></button>
        </form>
        <x-slot:buttons>
            <button class="cancel_interactive px-5 py-2.5" onclick="closeModal('fill-modal')">Cancel</button>
            <button class="interactive px-5 py-2.5" onclick="suggestFill()" dusk="fill-suggest">Suggest</button>
        </x-slot:buttons>
    </x-modal>

    <template id="fill-entry-template">
        <li class="guest-row">
            <span class="flex-1 min-w-0 truncate font-semibold" data-field="name"></span>
            <div class="flex items-center gap-1" title="How many customers arrive together">
                <button class="interactive px-2 py-1" data-action="decrease-guest" dusk="fill-decrease">-</button>
                <span class="w-6 text-center" data-field="quantity" dusk="fill-quantity"></span>
                <button class="interactive px-2 py-1" data-action="increase-guest" dusk="fill-increase">+</button>
            </div>
            <select class="underlined w-40" data-field="phase" dusk="fill-entry-phase"></select>
            <button class="interactive px-3 py-1" data-action="remove-guest" dusk="fill-remove">Remove</button>
        </li>
    </template>

    {{--| Confirm the suggestion of a fill, where guests can still be added and removed |--}}
    <x-modal id="fill-review-modal">
        <h3 class="title py-1">Confirm guests</h3>
        <div class="flex flex-col gap-3 w-full" style="min-width:44em">
            <p id="fill-summary" class="text-sm text-gray-500"></p>
            <p id="fill-empty" class="text-sm text-gray-500 hidden">Nothing was suggested. Add guests below or go back to raise the range</p>
            <ul id="fill-entries" class="guest-list w-full"></ul>
            <div class="flex items-center gap-3">
                <select id="fill-preset" class="underlined flex-1" dusk="fill-preset"></select>
                <select id="fill-phase" class="underlined w-40" dusk="fill-phase"></select>
                <button class="interactive px-3 py-1" onclick="addSuggestedGuest()" dusk="fill-add">Add guest</button>
            </div>
        </div>
        <x-slot:buttons>
            <button class="cancel_interactive px-5 py-2.5" onclick="closeModal('fill-review-modal')">Cancel</button>
            <button class="interactive px-5 py-2.5" onclick="backToFill()" dusk="fill-back">Back</button>
            <button class="interactive px-5 py-2.5" onclick="confirmFill()" dusk="fill-confirm">Add to day</button>
        </x-slot:buttons>
    </x-modal>

    {{--| Create / edit guest modal |--}}
    <x-modal id="guest-modal">
        <h3 id="guest-modal-title" class="title py-1">New Guest</h3>
        <form id="guest-form" class="flex flex-col gap-3 w-full" style="min-width:40em" onsubmit="event.preventDefault(); saveGuest()">
            {{--| A guest on the list is a customer, so only a random guest has these |--}}
            <div id="guest-person" class="flex flex-col gap-3">
                <div class="flex gap-3">
                    <x-form.input-wrapper label_text="Name" cls="flex-1">
                        <input type="text" name="name" class="underlined" maxlength="64" placeholder="Name..." required/>
                    </x-form.input-wrapper>
                    <x-form.input-wrapper label_text="Hidden name (optional)" cls="flex-1">
                        <input type="text" name="hidden_name" class="underlined" maxlength="64" placeholder="{{\App\Models\DnD\Restaurant\Customer::UNKNOWN_NAME}}" title="What players see until the name is revealed"/>
                    </x-form.input-wrapper>
                </div>
                <x-form.input-wrapper label_text="Description (optional)">
                    <textarea name="description" class="underlined" rows="2"></textarea>
                </x-form.input-wrapper>
            </div>

            {{--| How the customer tips, which a customer on the list can change too |--}}
            <div class="flex gap-3">
                <x-form.input-wrapper label_text="Tip expectation" cls="flex-1">
                    <input type="number" name="tip_expectation" class="underlined" min="1" max="5" step="1" value="1" title="How satisfied, from 1 to 5, a portion has to leave them to tip for it" required/>
                </x-form.input-wrapper>
                <x-form.input-wrapper label_text="Tip rate (%)" cls="flex-1">
                    <input type="number" name="tip_rate" class="underlined" min="0" max="10000" step="0.01" value="5" title="What they tip per portion as a share of its price, for meeting their expectation, twice that for one above it, and so on" required/>
                </x-form.input-wrapper>
                <x-form.input-wrapper label_text="Max tip" cls="flex-1">
                    <input type="number" name="tip_cap" class="underlined" min="0" step="0.01" value="20" data-money title="The most they tip for an order" required/>
                </x-form.input-wrapper>
            </div>

            {{--| How long the guest stays, which they can extend for lunch or another meal, each between a lowest and a
                highest. The rarity is used when a day is filled with random guests |--}}
            <div class="flex gap-3">
                <div id="guest-rarity" class="w-32">
                    <x-form.input-wrapper label_text="Rarity (1-10)">
                        <input type="number" name="rarity" class="underlined" min="1" max="10" step="1" value="3" title="From 1 for the most common guest to 10 for the rarest, which is the least likely to be picked" required dusk="preset-rarity"/>
                    </x-form.input-wrapper>
                </div>
                <x-form.input-wrapper label_text="Stay (minutes)" cls="flex-1">
                    <div class="flex items-center gap-2">
                        <input type="number" name="stay_min" class="underlined" min="1" max="1440" step="1" value="45" required title="How long the guest stays from when they arrive, at the least" dusk="guest-stay-min"/>
                        <span>-</span>
                        <input type="number" name="stay_max" class="underlined" min="1" max="1440" step="1" value="75" required title="How long the guest stays from when they arrive, at the most" dusk="guest-stay-max"/>
                    </div>
                </x-form.input-wrapper>
                <x-form.input-wrapper label_text="Extension (minutes)" cls="flex-1">
                    <div class="flex items-center gap-2">
                        <input type="number" name="extension_min" class="underlined" min="1" max="1440" step="1" value="45" required title="By how much the guest extends their stay, at the least" dusk="guest-extension-min"/>
                        <span>-</span>
                        <input type="number" name="extension_max" class="underlined" min="1" max="1440" step="1" value="75" required title="By how much the guest extends their stay, at the most" dusk="guest-extension-max"/>
                    </div>
                </x-form.input-wrapper>
                <x-form.input-wrapper label_text="Longest stay (minutes)" cls="flex-1">
                    <input type="number" name="max_stay" class="underlined" min="1" max="1440" step="1" value="180" required title="The longest the guest stays, however often they extend their stay" dusk="guest-max-stay"/>
                </x-form.input-wrapper>
            </div>

            <div class="flex gap-3">
                <x-form.input-wrapper label_text="Kitchen preferences" cls="flex-1">
                    <select name="kitchen_preference" class="underlined">
                        <option value="ignores">Does not care</option>
                        <option value="prefers">Prefers in kitchen</option>
                        <option value="always">Always in kitchen</option>
                    </select>
                </x-form.input-wrapper>
                <x-form.input-wrapper label_text="Sales preferences" cls="flex-1">
                    <select name="sales_preference" class="underlined">
                        <option value="ignores">Ignores sales</option>
                        <option value="mildly">Mildly prefers sales</option>
                        <option value="prefers">Prefers sales</option>
                        <option value="greatly">Greatly prefers sales</option>
                    </select>
                </x-form.input-wrapper>
                <x-form.input-wrapper label_text="Menu preferences" cls="flex-1">
                    <select name="menu_preference" class="underlined">
                        <option value="on_menu">Orders from the menu</option>
                        <option value="ignores">Also orders off the menu</option>
                    </select>
                </x-form.input-wrapper>
            </div>
            <div class="flex items-center gap-4">
                <label class="flex items-center gap-2" title="They order at the table, ignoring any auto-order">
                    <input type="checkbox" name="manual_order" class="w-4 h-4" onchange="syncOrderFields()" dusk="guest-manual-order"/> Manual order
                </label>
                {{--| The phases a random guest can be filled into a day in |--}}
                <div id="guest-phases" class="flex flex-1 flex-wrap justify-end gap-4" title="The phases the guest can be filled into a day in">
                    @foreach(['opening' => 'Opening', 'morning' => 'Morning', 'lunch_rush' => 'Lunch rush', 'afternoon' => 'Afternoon'] as $phase => $label)
                        <label class="flex items-center gap-2">
                            <input type="checkbox" data-preset-phase="{{$phase}}" class="w-4 h-4" checked dusk="preset-phase-{{$phase}}"/> {{$label}}
                        </label>
                    @endforeach
                </div>
            </div>
            {{--| What the guest orders by themselves once their order is taken, unless they order manually |--}}
            <div id="guest-own-order" class="flex flex-col gap-3">
                {{--| Each meal has its own tab and list of options |--}}
                <div class="flex border-b">
                    @foreach(['main' => 'Main', 'lunch' => 'Lunch', 'extended' => 'Extended'] as $meal => $label)
                        <button type="button" class="inventory-tab order-tab flex-1 py-2 {{$loop->first ? 'active' : ''}}" data-order-tab="{{$meal}}" onclick="switchOrderTab('{{$meal}}')" dusk="order-tab-{{$meal}}">
                            {{$label}} <span data-order-count="{{$meal}}" class="text-xs"></span>
                        </button>
                    @endforeach
                </div>
                @foreach(['main', 'lunch', 'extended'] as $meal)
                    <div class="order-panel flex flex-col gap-3 {{$loop->first ? '' : 'hidden'}}" data-order-panel="{{$meal}}">
                        <div class="flex gap-3 items-end">
                            {{--| The main meal always happens, so only the others have a chance |--}}
                            @if($meal !== 'main')
                                <x-form.input-wrapper label_text="Chance (%)" cls="w-28">
                                    <input type="number" name="{{$meal}}_chance" class="underlined" min="0" max="100" step="1" value="0" title="The chance the guest has this meal, rolled once they have finished eating and consider staying on" dusk="meal-chance-{{$meal}}"/>
                                </x-form.input-wrapper>
                            @endif
                            <x-form.input-wrapper label_text="Total budget (optional)" cls="flex-1">
                                <input type="number" name="{{$meal === 'main' ? 'budget' : $meal . '_budget'}}" class="underlined" min="0" step="0.01" data-money title="The most they spend on this meal in total, tips included" dusk="meal-budget-{{$meal}}"/>
                            </x-form.input-wrapper>
                            <button type="button" class="interactive px-3 py-1 whitespace-nowrap" onclick="addOrderOption('{{$meal}}')" dusk="order-option-add-{{$meal}}">+ Option</button>
                        </div>
                        <ul class="flex flex-col gap-3" data-order-options="{{$meal}}"></ul>
                    </div>
                @endforeach
            </div>
            <button type="submit" class="hidden"></button>
        </form>
        <x-slot:buttons>
            <button id="guest-modal-delete" class="interactive px-5 py-2.5 hidden" onclick="deleteGuest()">Delete</button>
            <button class="cancel_interactive px-5 py-2.5" onclick="closeModal('guest-modal')">Cancel</button>
            <button id="guest-modal-submit" class="interactive px-5 py-2.5" onclick="saveGuest()">Create</button>
        </x-slot:buttons>
    </x-modal>
@stop
