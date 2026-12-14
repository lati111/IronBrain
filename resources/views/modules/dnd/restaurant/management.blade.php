@extends('layouts.main')

@section('htmlTitle', $restaurant->name)
@section('title', $restaurant->name)

@section('header')
    @vite([
        'resources/css/modules/dnd/restaurant/restaurant.css',
        'resources/ts/modules/dnd/restaurant/management.ts',
    ])
@stop

@section('onload_functions', 'init()')

@section('content')
    {{--| Players move items between the storage spaces, see the recipes and use the conversions, so the rest is left out for them |--}}
    <div id="inventory" data-api-url="{{route('api.dnd.restaurant.inventory.get', ['restaurant_uuid' => $restaurant->uuid])}}"
         data-player="{{$isPlayer ? 1 : 0}}">

        {{--| Top bar |--}}
        <div class="flex justify-between items-center mb-4">
            {{--| Both sides share a width, so the title stays centred |--}}
            <div class="w-72 flex gap-4 whitespace-nowrap">
                <a href="{{route('dnd.restaurant.overview')}}" class="interactive">&larr; Restaurants</a>
                @unless($isPlayer)
                    <a href="{{route('dnd.restaurant.manage', ['restaurant_uuid' => $restaurant->uuid])}}" class="interactive" dusk="restaurant-manage">Manage restaurant</a>
                    <a href="{{route('dnd.restaurant.guestlist', ['restaurant_uuid' => $restaurant->uuid])}}" class="interactive" dusk="restaurant-guestlist">Guestlist</a>
                @endunless
                <a href="{{route('dnd.restaurant.finances', ['restaurant_uuid' => $restaurant->uuid])}}" class="interactive" dusk="restaurant-finances">Finances</a>
            </div>
            <div class="flex flex-col items-center">
                <h1 class="title">Inventory</h1>
                {{--| The restaurant's date, which ages the stored ingredients as it moves on |--}}
                <div class="flex items-center gap-2 text-sm text-gray-500">
                    <span id="inventory-date"></span>
                    @unless($isPlayer)
                        <button class="service-clock-step interactive" onclick="advanceDay()" dusk="advance-day">+1 day</button>
                    @endunless
                </div>
            </div>
            <div class="w-72 flex justify-end gap-4 whitespace-nowrap">
                @if($isPlayer)
                    {{--| Players join the service once it has been started |--}}
                    @if($restaurant->isInService())
                        <a href="{{route('dnd.restaurant.service', ['restaurant_uuid' => $restaurant->uuid])}}" class="interactive font-semibold" dusk="service-join">Join service</a>
                    @endif
                @else
                    <button class="interactive" onclick="openCreateStorageModal()" dusk="storage-create">+ New Storage Space</button>
                    @if($restaurant->isInService())
                        <a href="{{route('dnd.restaurant.service', ['restaurant_uuid' => $restaurant->uuid])}}" class="interactive font-semibold" dusk="service-continue">Continue service</a>
                    @else
                        <button class="interactive font-semibold" onclick="openModal('service-start-modal')" dusk="service-start">Start service</button>
                    @endif
                @endif
            </div>
        </div>

        <div class="flex gap-4 items-start">

            {{--| Sidebar |--}}
            {{--| Players see the recipes, and use the conversions by dropping stored stacks on them |--}}
            <aside id="inventory-sidebar" class="inventory-sidebar rounded shadow border gray-border">
                <div class="flex items-center border-b">
                    <button class="inventory-sidebar-toggle interactive px-2" onclick="toggleSidebar()" title="Collapse / expand">
                        <span class="inventory-sidebar-toggle-icon">&laquo;</span>
                    </button>
                    <div class="inventory-sidebar-body flex flex-1">
                        @unless($isPlayer)
                            <button class="inventory-tab active flex-1 py-2" data-tab="ingredient" onclick="switchTab('ingredient')">Ingredients</button>
                            <button class="inventory-tab flex-1 py-2" data-tab="equipment" onclick="switchTab('equipment')">Equipment</button>
                            <button class="inventory-tab flex-1 py-2" data-tab="cooker" onclick="switchTab('cooker')">Cookers</button>
                        @endunless
                        <button class="inventory-tab flex-1 py-2 {{$isPlayer ? 'active' : ''}}" data-tab="recipe" onclick="switchTab('recipe')">Recipes</button>
                        <button class="inventory-tab flex-1 py-2" data-tab="conversion" onclick="switchTab('conversion')">Conversions</button>
                    </div>
                </div>

                <div class="inventory-sidebar-body flex flex-col gap-2 p-2">
                    <input id="inventory-search" type="search" class="underlined w-full" placeholder="Search..." oninput="renderSidebar()">
                    <ul id="inventory-list" class="inventory-list"></ul>
                    {{--| Players choose what is on the menu as well |--}}
                    <button id="inventory-menu" class="interactive text-sm" onclick="openMenuModal()" dusk="menu-open">Menu</button>
                    @unless($isPlayer)
                        <button id="inventory-create-type" class="interactive text-sm" onclick="openCreateTypeModal()">+ New Ingredient</button>
                    @endunless
                </div>
            </aside>

            {{--| Storage area |--}}
            <div class="flex-1 flex flex-col gap-4 min-w-0">

                {{--| Ingredients brought in during service, saved until they are sorted into a storage space |--}}
                <section id="pile-storage" class="inventory-storage inventory-pile hidden">
                    <div class="inventory-storage-header">
                        <span class="font-semibold">Unsorted</span>
                    </div>
                    <div class="inventory-storage-items" data-items></div>
                </section>

                {{--| General storage. Hidden while empty, which is always the case when the page loads |--}}
                @unless($isPlayer)
                    <section id="general-storage" class="inventory-storage inventory-general empty" data-drop-target="general">
                        <div class="inventory-storage-header">
                            <span class="font-semibold">General Storage</span>
                        </div>
                        <div class="inventory-storage-items" data-items></div>
                    </section>
                @endunless

                {{--| Storage spaces |--}}
                <div id="storage-list" class="inventory-storage-list"></div>
                <p id="storage-empty" class="hidden text-center text-gray-400 py-6">No storage spaces yet</p>
            </div>
        </div>
    </div>

    {{--| Drop zone for removing items, pinned to the right edge of the viewport while an item is being dragged |--}}
    @unless($isPlayer)
        <div id="discard-edge" data-drop-target="discard">
            <img src="{{asset('img/icons/x.svg')}}" alt="" class="w-6 h-6">
            <span class="text-sm">Remove</span>
        </div>
    @endunless

    {{--| Templates |--}}
    <template id="list-row-template">
        <li class="inventory-list-row">
            <img data-field="icon" alt="" class="inventory-icon">
            <span data-field="name" class="flex-1 truncate"></span>
            <span data-field="stored" class="text-sm text-gray-500" title="Stored"></span>
            <button class="interactive px-2" data-action="edit" title="Edit">&#9998;</button>
            <button class="interactive px-2" data-action="remove" title="Remove">&minus;</button>
            <button class="interactive px-2" data-action="add" title="Add">+</button>
        </li>
    </template>

    {{--| The menu lists its recipes by type, then by category |--}}
    <template id="menu-type-template">
        <section class="menu-type">
            <h4 data-field="name" class="menu-type-name"></h4>
            <div data-field="groups"></div>
        </section>
    </template>

    <template id="menu-group-template">
        <div class="menu-group">
            <label class="menu-group-name">
                <input type="checkbox" data-field="toggle" class="w-4 h-4" title="Put the whole category on the menu or take it off">
                <span data-field="name"></span>
            </label>
            <div data-field="recipes"></div>
        </div>
    </template>

    <template id="menu-row-template">
        <label class="menu-row">
            <input type="checkbox" data-field="toggle" class="w-4 h-4">
            <span data-field="name" class="truncate"></span>
        </label>
    </template>

    <template id="menu-empty-template">
        <p class="text-center text-gray-400 text-sm py-4">No recipes yet</p>
    </template>

    <template id="recipe-component-template">
        <li class="recipe-component-row">
            <img data-field="icon" alt="" class="inventory-icon">
            <span data-field="name" class="flex-1 truncate"></span>
            <input type="number" data-field="amount" class="underlined w-16" min="1" required/>
            <button type="button" class="px-1" data-action="remove" title="Remove from recipe">
                <img src="{{asset('img/icons/x.svg')}}" alt="remove" class="interactive w-4 h-4">
            </button>
        </li>
    </template>

    {{--| When a recipe's equipment is used, shown in its row in the recipe modal |--}}
    <template id="equipment-usage-template">
        <span class="flex items-center gap-2">
            <select data-field="stage" class="underlined text-xs">
                @foreach(\App\Enum\DnD\Restaurant\EquipmentStage::cases() as $stage)
                    <option value="{{$stage->value}}" data-container="{{$stage->allowsContainer() ? 1 : 0}}">{{$stage->label()}}</option>
                @endforeach
            </select>
            <label class="flex items-center gap-1 text-xs">
                <input type="checkbox" data-field="container" class="w-3 h-3"> Container
            </label>
        </span>
    </template>

    <template id="item-template">
        <div class="inventory-item" draggable="true">
            <img data-field="icon" alt="" class="inventory-icon" draggable="false">
            <span data-field="name" class="truncate"></span>
            <span data-field="amount" class="inventory-item-amount"></span>
            {{--| How many days the stack has left before it expires |--}}
            <span data-field="expiry" class="inventory-item-expiry"></span>
        </div>
    </template>

    <template id="storage-template">
        {{--| The whole space can be dragged to reorder it, while drags starting on an item inside it move that item |--}}
        <section class="inventory-storage" data-drop-target="storage" draggable="true">
            <div class="inventory-storage-background"></div>
            <div class="inventory-storage-header">
                <span class="inventory-storage-handle">&#8942;&#8942;</span>
                <span data-field="name" class="font-semibold flex-1 truncate"></span>
                <span data-field="occupancy" class="text-sm"></span>
                <button class="interactive px-1" data-action="edit" title="Edit storage space" draggable="false">&#9998;</button>
                <button class="px-1" data-action="delete" title="Delete storage space">
                    <img src="{{asset('img/icons/x.svg')}}" alt="delete" class="interactive w-4 h-4" draggable="false">
                </button>
            </div>
            <div class="inventory-capacity-bar"><div data-field="capacity-fill"></div></div>
            <div class="inventory-storage-items" data-items></div>
        </section>
    </template>

    {{--| Create / edit storage modal |--}}
    <x-modal id="storage-create-modal">
        <h3 id="storage-modal-title" class="title py-1">New Storage Space</h3>
        <form id="storage-create-form" class="flex flex-col gap-3 w-full" onsubmit="event.preventDefault(); createStorage()">
            <x-form.input-wrapper label_text="Name">
                <input type="text" name="name" class="underlined" maxlength="64" placeholder="Name..." required/>
            </x-form.input-wrapper>
            <x-form.input-wrapper label_text="Capacity">
                <input type="number" name="capacity" class="underlined" min="1" value="100" required/>
            </x-form.input-wrapper>
            <x-form.input-wrapper label_text="Expiration multiplier">
                <input type="number" name="expiration_multiplier" class="underlined" min="0" step="0.01" value="1" required/>
            </x-form.input-wrapper>
            <x-form.input-wrapper label_text="Background image (optional)">
                <x-form.input.file_uploader name="background_image" accepts="image/*"/>
            </x-form.input-wrapper>
            {{-- Only offered while editing a storage space that has a background image --}}
            <div id="storage-remove-background" class="hidden">
                <x-form.input.checkbox name="remove_background_image" value="1" right_label="Remove the current background image"/>
            </div>
            <button type="submit" class="hidden"></button>
        </form>
        <x-slot:buttons>
            <button id="storage-modal-delete" class="interactive px-5 py-2.5 hidden" onclick="openDeleteEditedStorageModal()">Delete</button>
            <button class="cancel_interactive px-5 py-2.5" onclick="closeModal('storage-create-modal')">Cancel</button>
            <button id="storage-modal-submit" class="interactive px-5 py-2.5" dusk="confirm" onclick="createStorage()">Create</button>
        </x-slot:buttons>
    </x-modal>

    {{--| Create / edit ingredient modal |--}}
    <x-modal id="ingredient-create-modal">
        <h3 id="ingredient-modal-title" class="title py-1">New Ingredient</h3>
        <form id="ingredient-create-form" class="flex flex-col gap-3 w-full" onsubmit="event.preventDefault(); createIngredient()">
            <x-form.input-wrapper label_text="Name">
                <input type="text" name="name" class="underlined" maxlength="64" placeholder="Name..." required/>
            </x-form.input-wrapper>
            <x-form.input-wrapper label_text="Category (optional)">
                <input type="text" name="category" class="underlined" maxlength="64" placeholder="Category..." list="ingredient-category-options" autocomplete="off"/>
                <datalist id="ingredient-category-options"></datalist>
            </x-form.input-wrapper>
            <x-form.input-wrapper label_text="Tags (optional, comma separated)">
                <input type="text" name="tags" class="underlined" maxlength="255" placeholder="meat..." title="Every recipe using the ingredient gains these tags" dusk="ingredient-tags"/>
            </x-form.input-wrapper>
            <x-form.input-wrapper label_text="Expires in (days)">
                <input type="number" name="expires_in" class="underlined" min="0" value="7" required/>
            </x-form.input-wrapper>
            <x-form.input-wrapper label_text="Size">
                <input type="number" name="size" class="underlined" min="0.01" step="0.01" value="1" required/>
            </x-form.input-wrapper>
            {{-- Meals add up the quality of the ingredients they are made with as bonus quality, and their difficulty to the meal's --}}
            <x-form.input-wrapper label_text="Quality">
                <input type="number" name="quality" class="underlined" min="-9999" max="9999" step="1" value="0" required/>
            </x-form.input-wrapper>
            <x-form.input-wrapper label_text="Difficulty">
                <input type="number" name="difficulty" class="underlined" min="-9999" max="9999" step="1" value="0" title="Added to the difficulty of meals made with it" required/>
            </x-form.input-wrapper>
            <x-form.input-wrapper label_text="Variant of (optional)">
                <select id="ingredient-parent-select" name="parent_uuid" class="underlined">
                    <option value="">None</option>
                </select>
            </x-form.input-wrapper>
            <x-form.input-wrapper label_text="Icon (optional)">
                <x-form.input.file_uploader name="icon" accepts="image/*"/>
            </x-form.input-wrapper>
            <button type="submit" class="hidden"></button>
        </form>
        <x-slot:buttons>
            <button id="ingredient-modal-delete" class="interactive px-5 py-2.5 hidden" onclick="openDeleteTypeModal('ingredient')">Delete</button>
            <button class="cancel_interactive px-5 py-2.5" onclick="closeModal('ingredient-create-modal')">Cancel</button>
            <button id="ingredient-modal-submit" class="interactive px-5 py-2.5" onclick="createIngredient()">Create</button>
        </x-slot:buttons>
    </x-modal>

    {{--| Create / edit equipment modal |--}}
    <x-modal id="equipment-create-modal">
        <h3 id="equipment-modal-title" class="title py-1">New Equipment</h3>
        <form id="equipment-create-form" class="flex flex-col gap-3 w-full" onsubmit="event.preventDefault(); createEquipment()">
            <x-form.input-wrapper label_text="Name">
                <input type="text" name="name" class="underlined" maxlength="64" placeholder="Name..." required/>
            </x-form.input-wrapper>
            <x-form.input-wrapper label_text="Category">
                <select name="category" class="underlined" onchange="changeEquipmentCategory()" required>
                    @foreach(\App\Enum\DnD\Restaurant\EquipmentCategory::cases() as $category)
                        <option value="{{$category->value}}">{{$category->label()}}</option>
                    @endforeach
                </select>
            </x-form.input-wrapper>
            {{-- A variant takes the stats it leaves empty from its base, which are shown next to them --}}
            <x-form.input-wrapper label_text="Variant of (optional)">
                <select id="equipment-parent-select" name="parent_uuid" class="underlined" onchange="changeEquipmentParent()">
                    <option value="">None</option>
                </select>
            </x-form.input-wrapper>
            <x-form.input-wrapper label_text="Description (optional)">
                <textarea name="description" class="underlined" rows="2"></textarea>
            </x-form.input-wrapper>
            {{--| Only cooker modifiers convert a type of cooker into another |--}}
            <div id="equipment-modifier-row" class="flex gap-3 hidden">
                <x-form.input-wrapper label_text="Placed on" cls="flex-1">
                    <select name="modifier_from" class="underlined" dusk="equipment-modifier-from">
                        @foreach(\App\Enum\DnD\Restaurant\CookerType::cases() as $cookerType)
                            <option value="{{$cookerType->value}}">{{$cookerType->label()}}</option>
                        @endforeach
                    </select>
                </x-form.input-wrapper>
                <x-form.input-wrapper label_text="Acts as" cls="flex-1">
                    <select name="modifier_to" class="underlined" dusk="equipment-modifier-to">
                        @foreach(\App\Enum\DnD\Restaurant\CookerType::cases() as $cookerType)
                            <option value="{{$cookerType->value}}" @selected($cookerType === \App\Enum\DnD\Restaurant\CookerType::OVEN)>{{$cookerType->label()}}</option>
                        @endforeach
                    </select>
                </x-form.input-wrapper>
                <x-form.input-wrapper label_text="Conversion rate (%)" cls="flex-1">
                    <div class="flex items-center gap-3">
                        <input type="number" name="conversion_rate" class="underlined flex-1" min="1" max="100" step="0.01" value="100" dusk="equipment-conversion-rate" title="The share of the quality that is kept, where the rest is added to the cooking time, so 80 takes 20% longer"/>
                        <span data-base-stat="conversion_rate" class="text-sm text-gray-500 whitespace-nowrap hidden"></span>
                    </div>
                </x-form.input-wrapper>
            </div>
            @php($equipmentStats = [
                ['size', 'Size', 'min="0.01" step="0.01" value="1" required', ''],
                ['cleaning_time', 'Cleaning time (min)', 'min="0" step="0.01" value="0" required', ''],
                ['quality_bonus', 'Quality bonus', 'min="-9999" max="9999" step="1" value="0"', 'Added to the quality of meals made with it'],
                ['quality_multiplier', 'Quality multiplier', 'min="-1" max="999" step="0.01" value="0"', 'The share of the quality a meal has when it reaches this equipment that it gains as true quality, added up with the other equipment used, so 0.1 and 0.2 add 30%'],
            ])
            @foreach($equipmentStats as [$stat, $statLabel, $statAttributes, $statTitle])
                <x-form.input-wrapper :label_text="$statLabel">
                    <div class="flex items-center gap-3">
                        <input type="number" name="{{$stat}}" class="underlined flex-1" {!! $statAttributes !!} title="{{$statTitle}}"/>
                        <span data-base-stat="{{$stat}}" class="text-sm text-gray-500 whitespace-nowrap hidden"></span>
                    </div>
                </x-form.input-wrapper>
            @endforeach
            <x-form.input-wrapper label_text="Storage">
                {{--| A hidden field before the checkbox ensures an explicit 0 is sent when unchecked, instead of the field being left out |--}}
                <input type="hidden" name="requires_storage" value="0"/>
                <x-form.input.checkbox name="requires_storage" value="1" checked right_label="Requires storage"/>
            </x-form.input-wrapper>
            <button type="submit" class="hidden"></button>
        </form>
        <x-slot:buttons>
            <button id="equipment-modal-delete" class="interactive px-5 py-2.5 hidden" onclick="openDeleteTypeModal('equipment')">Delete</button>
            <button class="cancel_interactive px-5 py-2.5" onclick="closeModal('equipment-create-modal')">Cancel</button>
            <button id="equipment-modal-submit" class="interactive px-5 py-2.5" onclick="createEquipment()">Create</button>
        </x-slot:buttons>
    </x-modal>

    {{--| Create / edit recipe modal |--}}
    <x-modal id="recipe-modal">
        <h3 id="recipe-modal-title" class="title py-1">New Recipe</h3>
        @php($recipeComponentTabs = ['ingredient' => 'Ingredients', 'equipment' => 'Equipment', 'byproduct' => 'Byproducts'])
        <form id="recipe-form" class="flex flex-col gap-3 w-full" onsubmit="event.preventDefault(); saveRecipe()">
            <x-form.input-wrapper label_text="Name">
                <input type="text" name="name" class="underlined" maxlength="64" placeholder="Name..." required/>
            </x-form.input-wrapper>
            {{-- A variant adds to or takes away from its base recipe, which is chosen when it is created --}}
            <x-form.input-wrapper label_text="Variant of (optional)">
                <select id="recipe-parent-select" name="parent_uuid" class="underlined" onchange="changeRecipeParent()">
                    <option value="">None</option>
                </select>
            </x-form.input-wrapper>
            <p id="recipe-variant-hint" class="text-sm text-gray-500 hidden"></p>

            {{--| Tabs |--}}
            <div class="flex border-b">
                <button type="button" class="inventory-tab recipe-tab active flex-1 py-2" data-recipe-tab="details" onclick="switchRecipeTab('details')">Details</button>
                <button type="button" class="inventory-tab recipe-tab flex-1 py-2" data-recipe-tab="times" onclick="switchRecipeTab('times')">Times</button>
                @foreach($recipeComponentTabs as $componentType => $componentLabel)
                    <button type="button" class="inventory-tab recipe-tab flex-1 py-2" data-recipe-tab="{{$componentType}}" onclick="switchRecipeTab('{{$componentType}}')">
                        {{$componentLabel}} @if($componentType !== 'ingredient')<span data-recipe-count="{{$componentType}}" class="text-xs"></span>@endif
                    </button>
                @endforeach
            </div>

            {{--| Details |--}}
            <div class="recipe-panel flex flex-col gap-3" data-recipe-panel="details">
                {{-- A variant takes its type, category and tags from its base recipe --}}
                <div id="recipe-type-row" class="flex flex-wrap gap-3">
                    <x-form.input-wrapper label_text="Type" cls="flex-1">
                        <input type="text" name="type" class="underlined" maxlength="64" value="meal" list="recipe-type-options" autocomplete="off" required/>
                        <datalist id="recipe-type-options"></datalist>
                    </x-form.input-wrapper>
                    <x-form.input-wrapper label_text="Category (optional)" cls="flex-1">
                        <input type="text" name="category" class="underlined" maxlength="64" placeholder="Category..." list="recipe-category-options" autocomplete="off"/>
                        <datalist id="recipe-category-options"></datalist>
                    </x-form.input-wrapper>
                    <x-form.input-wrapper label_text="Tags (optional, comma separated)" cls="w-full">
                        <input type="text" name="tags" class="underlined" maxlength="255" placeholder="vegetarian, meat..." dusk="recipe-tags"/>
                    </x-form.input-wrapper>
                </div>
                <div class="flex gap-3">
                    <x-form.input-wrapper label_text="Price" cls="flex-1">
                        <input type="number" name="price" class="underlined" min="0" step="0.01" value="0" data-money required/>
                    </x-form.input-wrapper>
                    <x-form.input-wrapper label_text="Portions" cls="flex-1">
                        <input type="number" name="portions" class="underlined" min="1" value="1" required/>
                    </x-form.input-wrapper>
                    <x-form.input-wrapper label_text="Difficulty" cls="flex-1">
                        <input type="number" name="difficulty" class="underlined" min="0" value="0" required/>
                    </x-form.input-wrapper>
                </div>
                <x-form.input-wrapper label_text="Description (optional)">
                    <textarea name="description" class="underlined" rows="2"></textarea>
                </x-form.input-wrapper>
                <x-form.input-wrapper label_text="Cooker type">
                    <select name="cooker_type" class="underlined" title="The type of cooker it is cooked in. A cooker modifier lets another type cook it. With none, it is ready to serve once prepped" dusk="recipe-cooker-type">
                        <option value="">None</option>
                        @foreach(\App\Enum\DnD\Restaurant\CookerType::cases() as $cookerType)
                            <option value="{{$cookerType->value}}">{{$cookerType->label()}}</option>
                        @endforeach
                    </select>
                </x-form.input-wrapper>
            </div>

            {{--| Times |--}}
            <div class="recipe-panel flex flex-col gap-3 hidden" data-recipe-panel="times">
                <div class="flex gap-3">
                    <x-form.input-wrapper label_text="Prep time (min)" cls="flex-1">
                        <input type="number" name="prep_time" class="underlined" min="0" value="0" required/>
                    </x-form.input-wrapper>
                    <x-form.input-wrapper label_text="Cooking time (min)" cls="flex-1">
                        <input type="number" name="cooking_time" class="underlined" min="0" value="0" required/>
                    </x-form.input-wrapper>
                    <x-form.input-wrapper label_text="Eating time (min)" cls="flex-1">
                        <input type="number" name="consume_time" class="underlined" min="0" value="10" title="How long a customer takes to eat a portion at normal speed" required/>
                    </x-form.input-wrapper>
                    <x-form.input-wrapper label_text="Plating time (min)" cls="flex-1">
                        <input type="number" name="plating_speed" class="underlined" min="0" step="0.01" value="0.5" title="How long plating a portion takes at normal speed, which can be a fraction"/>
                    </x-form.input-wrapper>
                </div>
                <div class="flex gap-3">
                    <x-form.input-wrapper label_text="Servable for (hours)" cls="flex-1">
                        <input type="number" name="servable_for" class="underlined" min="0" value="0" title="After this the dish is old, which costs satisfaction. 0 never gets old" required/>
                    </x-form.input-wrapper>
                    <x-form.input-wrapper label_text="Expires in (days)" cls="flex-1">
                        <input type="number" name="expires_in" class="underlined" min="0" value="0" title="After this the dish can't be served any more. 0 never expires" required/>
                    </x-form.input-wrapper>
                </div>
                <div class="flex gap-3">
                    <x-form.input-wrapper label_text="Fresh for (min)" cls="flex-1">
                        <input type="number" name="fresh_for" class="underlined" min="0" value="30" required/>
                    </x-form.input-wrapper>
                    <x-form.input-wrapper label_text="Fresh bonus" cls="flex-1">
                        <input type="number" name="fresh_bonus" class="underlined" min="0" value="2" title="The quality a fresh dish adds when served, less as it gets less fresh" required/>
                    </x-form.input-wrapper>
                </div>
                <div id="recipe-temperature-row" class="flex gap-4 items-center text-sm" role="radiogroup">
                    <span>Served</span>
                    <label class="flex gap-1 items-center"><input type="radio" name="temperature" value="" checked onchange="changeRecipeTemperature()" dusk="recipe-temperature-any"/> Any</label>
                    <label class="flex gap-1 items-center"><input type="radio" name="temperature" value="hot" onchange="changeRecipeTemperature()" dusk="recipe-temperature-hot"/> Hot</label>
                    <label class="flex gap-1 items-center"><input type="radio" name="temperature" value="cold" onchange="changeRecipeTemperature()" dusk="recipe-temperature-cold"/> Cold</label>
                </div>
                <div class="flex gap-3">
                    <x-form.input-wrapper label_text="Hot / cold for (min)" cls="flex-1">
                        <input type="number" name="temperature_for" class="underlined" min="0" value="0" title="How long the dish stays hot or cold once it leaves a cooker" required/>
                    </x-form.input-wrapper>
                    <x-form.input-wrapper label_text="Heating / cooling time (min)" cls="flex-1">
                        <input type="number" name="temperature_time" class="underlined" min="0" value="0" title="How long a lukewarm dish takes on a cooker to get hot or cold again" required/>
                    </x-form.input-wrapper>
                    <x-form.input-wrapper label_text="Reheat penalty" cls="flex-1">
                        <input type="number" name="reheat_penalty" class="underlined" min="0" value="0" title="The quality lost by reheating a dish that had gone fully lukewarm" required/>
                    </x-form.input-wrapper>
                </div>
            </div>

            {{--| Ingredients and the other meals the recipe requires, equipment, and the ingredients it produces as byproducts |--}}
            @foreach($recipeComponentTabs as $componentType => $componentLabel)
                <div class="recipe-panel flex flex-col gap-3 hidden" data-recipe-panel="{{$componentType}}">
                    @foreach($componentType === 'ingredient' ? ['ingredient' => 'Ingredients', 'meal' => 'Meals'] : [$componentType => $componentLabel] as $listKind => $listLabel)
                        <div class="recipe-components">
                            @if($componentType === 'ingredient')
                                <span class="text-sm">{{$listLabel}} <span data-recipe-count="{{$listKind}}" class="text-xs"></span></span>
                            @endif
                            <ul id="recipe-{{$listKind}}-list" class="recipe-component-list"></ul>
                            <div class="flex gap-2 items-center">
                                <select id="recipe-{{$listKind}}-select" class="underlined flex-1"></select>
                                <button type="button" class="interactive px-2 text-sm" onclick="addRecipeComponent('{{$listKind}}')">+ Add</button>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endforeach
            <button type="submit" class="hidden"></button>
        </form>
        <x-slot:buttons>
            <button id="recipe-modal-delete" class="interactive px-5 py-2.5 hidden" onclick="openDeleteTypeModal('recipe')">Delete</button>
            <button class="cancel_interactive px-5 py-2.5" onclick="closeModal('recipe-modal')">Cancel</button>
            <button id="recipe-modal-submit" class="interactive px-5 py-2.5" onclick="saveRecipe()">Create</button>
        </x-slot:buttons>
    </x-modal>

    {{--| The menu, with the presets it is saved to and loaded from |--}}
    <x-modal id="menu-modal">
        <h3 class="title py-1">Menu</h3>
        <div class="flex flex-col gap-2 w-full">
            <div class="flex items-center gap-2">
                <select id="menu-preset-select" class="underlined flex-1" dusk="menu-preset-select"></select>
                <button class="interactive px-2" onclick="loadMenuPreset()" dusk="menu-preset-load">Load</button>
                <button class="interactive px-2" onclick="updateMenuPreset()" dusk="menu-preset-update">Update</button>
            </div>
            <div class="flex items-center gap-2">
                <input id="menu-preset-name" type="text" class="underlined flex-1" maxlength="64" placeholder="Name of a new saved menu" dusk="menu-preset-name">
                <button class="interactive px-2" onclick="saveMenuPreset()" dusk="menu-preset-save">Save</button>
            </div>
        </div>
        <div id="menu-list" class="menu-list w-full"></div>
        <x-slot:buttons>
            <button class="interactive px-5 py-2.5" onclick="closeModal('menu-modal')">Close</button>
        </x-slot:buttons>
    </x-modal>

    {{--| Amount modal, used both for adding stock and for moving part of a stack |--}}
    <x-modal id="amount-modal">
        <h3 id="amount-modal-title" class="title py-1"></h3>
        <form class="w-full" onsubmit="event.preventDefault(); confirmAmount()">
            <x-form.input-wrapper label_text="Amount">
                <input id="amount-modal-input" type="number" class="underlined" value="1" required/>
            </x-form.input-wrapper>
        </form>
        <x-slot:buttons>
            <button class="cancel_interactive px-5 py-2.5" onclick="closeModal('amount-modal')">Cancel</button>
            <button class="interactive px-5 py-2.5" onclick="confirmAmount()">Confirm</button>
        </x-slot:buttons>
    </x-modal>

    {{--| Start service modal |--}}
    <x-modal id="service-start-modal">
        <h3 class="title py-1">Start service</h3>
        <form id="service-start-form" method="POST" class="flex flex-col gap-3 w-full"
              action="{{route('dnd.restaurant.service.start', ['restaurant_uuid' => $restaurant->uuid])}}">
            @csrf
            <x-form.input-wrapper label_text="Starting time">
                <input type="time" name="time" class="underlined" value="{{substr($restaurant->opening_time, 0, 5)}}" required/>
            </x-form.input-wrapper>
        </form>
        <x-slot:buttons>
            <button class="cancel_interactive px-5 py-2.5" onclick="closeModal('service-start-modal')">Cancel</button>
            <button type="submit" form="service-start-form" class="interactive px-5 py-2.5" dusk="service-start-confirm">Start</button>
        </x-slot:buttons>
    </x-modal>

    {{--| Delete storage modal |--}}
    {{--| The stored ingredients that expired as the date moved on, which have been thrown away |--}}
    <x-modal id="expired-modal">
        <h3 class="title py-1">Expired</h3>
        <ul id="expired-items" class="w-full"></ul>
        <x-slot:buttons>
            <button class="interactive px-5 py-2.5" onclick="closeModal('expired-modal')">Throw away</button>
        </x-slot:buttons>
    </x-modal>

    <x-modal id="storage-delete-modal">
        <h3 class="title py-1">Delete storage space</h3>
        <p class="text-center">
            Are you sure you want to delete <span id="storage-delete-name" class="font-semibold"></span>?
        </p>
        <x-slot:buttons>
            <button class="cancel_interactive px-5 py-2.5" onclick="closeModal('storage-delete-modal')">Cancel</button>
            <button class="interactive px-5 py-2.5" onclick="deleteStorage()">Delete</button>
        </x-slot:buttons>
    </x-modal>

    {{--| Create / edit conversion modal |--}}
    <x-modal id="conversion-modal">
        <h3 id="conversion-modal-title" class="title py-1">New Conversion</h3>
        <form id="conversion-form" class="flex flex-col gap-3 w-full" onsubmit="event.preventDefault(); saveConversion()">
            <x-form.input-wrapper label_text="Converts">
                <select name="input_uuid" class="underlined" required></select>
            </x-form.input-wrapper>
            <div class="flex gap-3">
                <x-form.input-wrapper label_text="Into" cls="flex-1">
                    <select name="output_uuid" class="underlined" required></select>
                </x-form.input-wrapper>
                <x-form.input-wrapper label_text="Amount per piece" cls="w-32">
                    <input type="number" name="output_amount" class="underlined" min="0.01" step="0.01" value="1" required/>
                </x-form.input-wrapper>
            </div>
            <x-form.input-wrapper label_text="Minutes per piece during service">
                <input type="number" name="minutes" class="underlined" min="0" step="0.01" value="0" required/>
            </x-form.input-wrapper>
            <button type="submit" class="hidden"></button>
        </form>
        <x-slot:buttons>
            <button id="conversion-modal-delete" class="interactive px-5 py-2.5 hidden" onclick="openDeleteTypeModal('conversion')">Delete</button>
            <button class="cancel_interactive px-5 py-2.5" onclick="closeModal('conversion-modal')">Cancel</button>
            <button id="conversion-modal-submit" class="interactive px-5 py-2.5" onclick="saveConversion()">Create</button>
        </x-slot:buttons>
    </x-modal>

    {{--| Create / edit cooker modal |--}}
    <x-modal id="cooker-modal">
        <h3 id="cooker-modal-title" class="title py-1">New Cooker</h3>
        <form id="cooker-form" class="flex flex-col gap-3 w-full" onsubmit="event.preventDefault(); saveCooker()">
            <x-form.input-wrapper label_text="Name">
                <input type="text" name="name" class="underlined" maxlength="64" placeholder="Name..." required/>
            </x-form.input-wrapper>
            <x-form.input-wrapper label_text="Type">
                <select name="type" class="underlined" dusk="cooker-type" required>
                    @foreach(\App\Enum\DnD\Restaurant\CookerType::cases() as $cookerType)
                        <option value="{{$cookerType->value}}">{{$cookerType->label()}}</option>
                    @endforeach
                </select>
            </x-form.input-wrapper>
            <x-form.input-wrapper label_text="Description (optional)">
                <textarea name="description" class="underlined" rows="2"></textarea>
            </x-form.input-wrapper>
            <div class="flex gap-3">
                <x-form.input-wrapper label_text="Amount" cls="flex-1">
                    <input type="number" name="amount" class="underlined" min="0" max="9999" step="1" value="1" title="How many of it the restaurant has, each cooking one meal" required/>
                </x-form.input-wrapper>
                <x-form.input-wrapper label_text="Speed multiplier" cls="flex-1">
                    <input type="number" name="multiplier" class="underlined" min="0" step="0.01" value="1" required/>
                </x-form.input-wrapper>
            </div>
            <div class="flex gap-3">
                <x-form.input-wrapper label_text="Quality bonus" cls="flex-1">
                    <input type="number" name="quality_bonus" class="underlined" min="-9999" max="9999" step="1" value="0" title="Added to the quality of meals cooked in it"/>
                </x-form.input-wrapper>
                <x-form.input-wrapper label_text="Quality multiplier" cls="flex-1">
                    <input type="number" name="quality_multiplier" class="underlined" min="-1" max="999" step="0.01" value="1" title="The share of the quality a meal has when it reaches the cooker that it gains as true quality"/>
                </x-form.input-wrapper>
            </div>
            <button type="submit" class="hidden"></button>
        </form>
        <x-slot:buttons>
            <button id="cooker-modal-delete" class="interactive px-5 py-2.5 hidden" onclick="openDeleteTypeModal('cooker')">Delete</button>
            <button class="cancel_interactive px-5 py-2.5" onclick="closeModal('cooker-modal')">Cancel</button>
            <button id="cooker-modal-submit" class="interactive px-5 py-2.5" onclick="saveCooker()">Create</button>
        </x-slot:buttons>
    </x-modal>

    {{--| Delete ingredient / equipment / cooker / recipe / conversion modal |--}}
    <x-modal id="type-delete-modal">
        <h3 id="type-delete-title" class="title py-1"></h3>
        <p class="text-center">
            Are you sure you want to delete <span id="type-delete-name" class="font-semibold"></span>?
        </p>
        <x-slot:buttons>
            <button class="cancel_interactive px-5 py-2.5" onclick="cancelDeleteType()">Cancel</button>
            <button class="interactive px-5 py-2.5" onclick="deleteType()">Delete</button>
        </x-slot:buttons>
    </x-modal>
@endsection
