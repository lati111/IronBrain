@extends('layouts.main')

@section('htmlTitle', $restaurant->name)
@section('title', $restaurant->name)

@section('header')
    @vite([
        'resources/css/modules/dnd/restaurant/restaurant.css',
        'resources/ts/modules/dnd/restaurant/finances.ts',
    ])
@stop

@section('onload_functions', 'init()')

@section('content')
    <div id="finances" data-api-url="{{route('api.dnd.restaurant.finances.get', ['restaurant_uuid' => $restaurant->uuid])}}"
         data-overview-url="{{route('api.dnd.restaurant.finances.overview', ['restaurant_uuid' => $restaurant->uuid])}}"
         data-supply-url="{{route('api.dnd.restaurant.finances.supply.get', ['restaurant_uuid' => $restaurant->uuid])}}"
         data-date="{{$restaurant->date->format('Y-m-d')}}"
         data-player="{{$isPlayer ? 1 : 0}}">

        {{--| Top bar |--}}
        <div class="flex justify-between items-center mb-4">
            <a href="{{route('dnd.restaurant.management', ['restaurant_uuid' => $restaurant->uuid])}}" class="interactive w-64">&larr; Management</a>
            <h1 class="title">Finances</h1>
            <button class="interactive w-64 text-right" onclick="openTransactionModal()" dusk="transaction-create">+ New Transaction</button>
        </div>

        {{--| Everything between two dates, grouped |--}}
        <section class="finance-block">
            <h2 class="finance-section-title">Overview</h2>
            <form id="overview-form" class="flex items-end gap-3 mb-2" onsubmit="event.preventDefault(); loadOverview()">
                <x-form.input-wrapper label_text="From" cls="w-44">
                    <input type="date" name="from" class="underlined" dusk="overview-from" required/>
                </x-form.input-wrapper>
                <x-form.input-wrapper label_text="To" cls="w-44">
                    <input type="date" name="to" class="underlined" dusk="overview-to" required/>
                </x-form.input-wrapper>
                <button type="submit" class="interactive px-5 py-2" dusk="overview-load">Show</button>
            </form>
            <div id="overview-body" dusk="overview-body"></div>
        </section>

        {{--| Supply orders, which are delivered on the same day every month |--}}
        @unless($isPlayer)
            <section class="finance-block">
                <div class="flex justify-between items-center">
                    <h2 class="finance-section-title">Supply orders</h2>
                    <button class="interactive" onclick="openSupplyModal()" dusk="supply-create">+ New Supply Order</button>
                </div>
                <ul id="supply-list" class="finance-list" dusk="supply-list"></ul>
            </section>
        @endunless

        {{--| The transactions, the most recent first |--}}
        <h2 class="finance-section-title finance-block">Transactions</h2>
        <ul id="finance-list" class="finance-list"></ul>
    </div>

    <template id="supply-row-template">
        <li class="finance-row" dusk="supply-row">
            <span data-field="day" class="finance-row-date"></span>
            <span data-field="title" class="flex-1 truncate"></span>
            <span data-field="cost" class="finance-amount negative"></span>
            <button class="cancel_interactive px-2" data-field="delete" dusk="supply-delete">Cancel</button>
        </li>
    </template>

    <template id="finance-row-template">
        <li class="finance-row" role="button" tabindex="0">
            <span data-field="date" class="finance-row-date"></span>
            <span data-field="title" class="flex-1 truncate"></span>
            <span data-field="amount" class="finance-amount"></span>
        </li>
    </template>

    {{--| The details of a transaction |--}}
    <x-modal id="finance-modal">
        <div class="finance-details">
            <h3 id="finance-modal-title" class="title py-1 text-center"></h3>
            <p id="finance-modal-meta" class="text-center text-sm text-gray-500"></p>

            {{--| More about the transaction, when it has a description |--}}
            <textarea id="finance-modal-description" class="finance-description hidden" rows="4" readonly></textarea>
            <div id="finance-modal-body" class="flex flex-col gap-4 mt-4"></div>
        </div>
    </x-modal>

    {{--| Set up a supply order |--}}
    @unless($isPlayer)
        <x-modal id="supply-modal">
            <h3 class="title py-1">New Supply Order</h3>
            <form id="supply-form" class="flex flex-col gap-3 w-full" onsubmit="event.preventDefault(); createSupplyOrder()">
                <x-form.input-wrapper label_text="Name">
                    <input type="text" name="name" class="underlined" maxlength="255" placeholder="Name..." required/>
                </x-form.input-wrapper>
                <div class="flex gap-3">
                    <x-form.input-wrapper label_text="Day of the month" cls="w-40">
                        <input type="number" name="day" class="underlined" min="1" max="31" step="1" value="1" required/>
                    </x-form.input-wrapper>
                    <x-form.input-wrapper label_text="Cost" cls="flex-1">
                        <input type="number" name="cost" class="underlined" min="1" step="1" value="1" data-money required/>
                    </x-form.input-wrapper>
                </div>
                <label class="flex items-center gap-2 text-sm cursor-pointer">
                    <input type="checkbox" name="deliver_now" value="1" dusk="supply-deliver-now"/>
                    Deliver today as well
                </label>
                <div id="supply-items" class="flex flex-col gap-2"></div>
                <button type="button" class="interactive self-start" onclick="addSupplyItem()" dusk="supply-add-item">+ Ingredient</button>
                <button type="submit" class="hidden"></button>
            </form>
            <x-slot:buttons>
                <button class="cancel_interactive px-5 py-2.5" onclick="closeModal('supply-modal')">Cancel</button>
                <button class="interactive px-5 py-2.5" dusk="supply-confirm" onclick="createSupplyOrder()">Add</button>
            </x-slot:buttons>
        </x-modal>
    @endunless

    {{--| Add a transaction by hand |--}}
    <x-modal id="transaction-modal">
        <h3 class="title py-1">New Transaction</h3>
        <form id="transaction-form" class="flex flex-col gap-3 w-full" onsubmit="event.preventDefault(); createTransaction()">
            <x-form.input-wrapper label_text="Title">
                <input type="text" name="title" class="underlined" maxlength="255" placeholder="Title..." required/>
            </x-form.input-wrapper>
            <div class="flex gap-3">
                <x-form.input-wrapper label_text="Money" cls="w-32">
                    <select name="direction" class="underlined">
                        <option value="in">In</option>
                        <option value="out">Out</option>
                    </select>
                </x-form.input-wrapper>
                <x-form.input-wrapper label_text="Amount" cls="flex-1">
                    <input type="number" name="amount" class="underlined" min="0.01" step="0.01" value="0" data-money required/>
                </x-form.input-wrapper>
            </div>
            <x-form.input-wrapper label_text="Description (optional)">
                <textarea name="description" class="underlined" rows="4" placeholder="Description..."></textarea>
            </x-form.input-wrapper>
            <button type="submit" class="hidden"></button>
        </form>
        <x-slot:buttons>
            <button class="cancel_interactive px-5 py-2.5" onclick="closeModal('transaction-modal')">Cancel</button>
            <button class="interactive px-5 py-2.5" dusk="transaction-confirm" onclick="createTransaction()">Add</button>
        </x-slot:buttons>
    </x-modal>
@stop
