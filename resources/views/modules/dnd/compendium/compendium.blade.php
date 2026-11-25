@extends('layouts.main')

@section('htmlTitle', 'Compendium')
@section('title', 'Compendium')

@section('header')
    @vite([
        'resources/css/modules/dnd/compendium/compendium.css',
        'resources/ts/modules/dnd/compendium/compendium.ts',
    ])
@stop

@section('onload_functions', 'init()')

@section('content')
    <div id="compendium" class="flex gap-4 items-start"
         data-api-url="{{route('api.dnd.compendium.get')}}"
         data-sizes="{{json_encode($sizes)}}"
         data-elements="{{json_encode($elements)}}"
         data-conditions="{{json_encode($conditions)}}"
         data-reaction-triggers="{{json_encode($reactionTriggers)}}"
         data-variables="{{json_encode($variables)}}">

        {{--| Sidebar |--}}
        <aside id="compendium-sidebar" class="compendium-sidebar rounded shadow border gray-border">
            <div class="flex items-center gap-2 p-2 border-b">
                <input id="creature-search" type="search" class="underlined flex-1 min-w-0" placeholder="Search creatures... ( / )"
                       oninput="renderSidebar()" autocomplete="off">
                <button class="interactive px-2 whitespace-nowrap" onclick="openCreateModal()" title="New creature" dusk="creature-create">+ New</button>
            </div>
            <div class="compendium-filters">
                <select id="filter-major" class="rank-major" onchange="renderSidebar()" title="Filter by major type"></select>
                <select id="filter-minor" class="rank-minor" onchange="renderSidebar()" title="Filter by minor type"></select>
            </div>
            <ul id="creature-list" class="compendium-list"></ul>
            <p id="creature-count" class="text-xs text-gray-400 text-center py-1 border-t"></p>
        </aside>

        {{--| Statblock |--}}
        <main class="flex-1 min-w-0">
            <div id="creature-empty" class="compendium-empty rounded shadow border gray-border">
                <p class="text-gray-500">Pick a creature from the list, or start a new one.</p>
                <button class="interactive px-5 py-2" onclick="openCreateModal()">+ New creature</button>
            </div>

            <form id="creature-form" class="statblock rounded shadow border gray-border hidden" autocomplete="off"
                  onsubmit="event.preventDefault()">

                {{--| Name and size |--}}
                <div class="flex items-start gap-3">
                    <div class="flex-1 min-w-0">
                        <input type="text" name="name" class="statblock-name" maxlength="64" placeholder="Creature name" required dusk="creature-name">
                        <div class="statblock-subtitle">
                            <select name="base_size" title="Size">
                                @foreach($sizes as $step => $label)
                                    <option value="{{$step}}">{{$label}}</option>
                                @endforeach
                            </select>
                            {{--| The creature's type is whatever its creature templates make it |--}}
                            <span id="template-chips" class="statblock-chips"></span>
                        </div>
                    </div>
                    <span id="save-status" class="save-status" data-status="saved">Saved</span>
                </div>

                <div class="statblock-rule"></div>

                {{--| Defences and speeds |--}}
                <dl class="statblock-properties">
                    <div class="statblock-vitals">
                        <dt>Hit Points</dt>
                        <dd><input type="number" name="base_hp" min="1" max="100000" required></dd>
                        <dt>Armor Class</dt>
                        <dd class="statblock-ac">
                            <input type="text" name="base_ac" maxlength="255" placeholder="10+DEX" required
                                   title="A formula, which can use variables such as DEX" dusk="creature-ac">
                            <span class="text-sm" data-ac></span>
                        </dd>
                        <dt>Proficiency</dt>
                        <dd><input type="number" name="proficiency_bonus" min="0" max="20" required></dd>
                        <dt>Legendary</dt>
                        <dd><input type="number" name="legendary_actions" min="0" max="10" placeholder="0"
                                   title="How many legendary actions the creature can take between its turns, regained at the start of its turn"
                                   dusk="creature-legendary"></dd>
                        <button type="button" class="interactive px-2 statblock-dcs-open" onclick="openDcModal()"
                                title="Add and edit the DCs of the creature, which formulas can use by their code" dusk="dc-open">DCs</button>
                    </div>
                    <div>
                        <dt>Speed</dt>
                        <dd class="flex-wrap">
                            @foreach($speeds as $column => $label)
                                <label class="statblock-speed" data-speed="{{$column}}">
                                    @if($column !== 'base_walk_speed')<span>{{strtolower($label)}}</span>@endif
                                    <input type="number" name="{{$column}}" min="0" max="1000" step="5" placeholder="—"
                                           @required($column === 'base_walk_speed')>
                                    <span class="text-gray-400">ft.</span>
                                </label>
                            @endforeach
                        </dd>
                    </div>
                    {{--| Worked out from the creature's templates and traits |--}}
                    <div id="creature-resistances" class="contents"></div>
                </dl>

                <div class="statblock-rule"></div>

                {{--| Ability scores, with their modifiers worked out as they are typed |--}}
                <div class="statblock-abilities">
                    @foreach($abilities as $column => $label)
                        <div>
                            <span class="font-semibold">{{$label}}</span>
                            <span class="statblock-score">
                                <input type="number" name="{{$column}}" min="0" max="100" required>
                                <span class="text-sm" data-modifier="{{$column}}"></span>
                            </span>
                            <span class="statblock-save">
                                <select name="save_{{\Illuminate\Support\Str::after($column, 'base_')}}" title="Saving throw proficiency: none, half, proficient or expertise">
                                    <option value="0">—</option>
                                    <option value="0.5">Half</option>
                                    <option value="1">Prof</option>
                                    <option value="2">Exp</option>
                                </select>
                                <span class="text-sm" data-save="{{$column}}"></span>
                            </span>
                        </div>
                    @endforeach
                </div>

                <div class="statblock-rule"></div>

                {{--| Traits |--}}
                <div class="statblock-links">
                    <div class="statblock-links-heading">
                        <h4>Traits</h4>
                        <button type="button" class="interactive px-2 statblock-links-add" onclick="openTraitModal()"
                                title="Choose and edit traits" dusk="trait-open">Edit</button>
                    </div>
                </div>

                {{--| What the templates and traits grant, filled in as they are added |--}}
                <div id="creature-features"></div>
            </form>
        </main>
    </div>

    {{--| Templates |--}}
    <template id="creature-row-template">
        <li class="compendium-row" tabindex="0">
            <div class="flex flex-col flex-1 min-w-0">
                <span data-field="name" class="truncate font-semibold"></span>
                <small data-field="meta" class="text-gray-500 truncate"></small>
            </div>
            <button type="button" class="compendium-row-delete" data-action="delete" title="Delete" dusk="creature-delete">&times;</button>
        </li>
    </template>

    {{--| Create creature modal |--}}
    <x-modal id="creature-create-modal">
        <h3 class="title py-1">New Creature</h3>
        <form id="creature-create-form" class="flex flex-col gap-3 w-full" onsubmit="event.preventDefault(); createCreature()">
            <x-form.input-wrapper label_text="Name">
                <input type="text" name="name" class="underlined" maxlength="64" placeholder="Name..." required/>
            </x-form.input-wrapper>
            <button type="submit" class="hidden"></button>
        </form>
        <x-slot:buttons>
            <button class="cancel_interactive px-5 py-2.5" onclick="closeModal('creature-create-modal')">Cancel</button>
            <button class="interactive px-5 py-2.5" dusk="confirm" onclick="createCreature()">Create</button>
        </x-slot:buttons>
    </x-modal>

    {{--| Creature templates modal |--}}
    <x-modal id="template-modal">
        <h3 class="title py-1">Creature templates</h3>
        <div class="template-modal">
            <div class="template-list-pane">
                <div class="flex items-center gap-2 p-2 border-b">
                    <input id="template-search" type="search" class="underlined flex-1 min-w-0" placeholder="Search templates..."
                           oninput="renderTemplateList()" autocomplete="off">
                    <button type="button" class="interactive px-2 whitespace-nowrap" onclick="startNewTemplate()" dusk="template-create">+ New</button>
                </div>
                <ul id="template-list" class="template-list"></ul>
            </div>
            <div id="template-detail" class="template-detail-pane"></div>
        </div>
    </x-modal>

    {{--| Traits modal |--}}
    <x-modal id="trait-modal">
        <h3 class="title py-1">Traits</h3>
        <div class="template-modal trait-modal">
            <div class="template-list-pane">
                <div class="flex items-center gap-2 p-2 border-b">
                    <input id="trait-search" type="search" class="underlined flex-1 min-w-0" placeholder="Search traits..."
                           oninput="renderTraitList()" autocomplete="off">
                    <button type="button" class="interactive px-2 whitespace-nowrap" onclick="startNewTrait()" dusk="trait-create">+ New</button>
                </div>
                <ul id="trait-list" class="template-list"></ul>
            </div>
            <div id="trait-detail" class="template-detail-pane"></div>
        </div>
    </x-modal>

    {{--| DCs modal |--}}
    <x-modal id="dc-modal">
        <h3 class="title py-1">DCs</h3>
        <div class="dc-modal">
            <p class="text-sm text-gray-500">
                Formulas use a DC by its code, such as a saving throw with a DC of <code>SPELL_SAVE_WIZARD</code>.
            </p>
            <div class="dc-row dc-row-labels">
                <span class="dc-name">Name</span>
                <span class="dc-code">Code</span>
                <span class="dc-formula">Formula</span>
            </div>
            <div id="dc-list" class="flex flex-col gap-2"></div>
            <button id="dc-add" type="button" class="effect-add-button self-start" onclick="addDc()" dusk="dc-add">+ Add DC</button>
            <p id="dc-error" class="text-sm text-red-600" role="alert"></p>
        </div>
        <x-slot:buttons>
            <button class="cancel_interactive px-5 py-2.5" onclick="closeModal('dc-modal')">Cancel</button>
            <button class="interactive px-5 py-2.5" dusk="dc-save" onclick="saveDcs()">Save</button>
        </x-slot:buttons>
    </x-modal>

    {{--| Delete creature modal |--}}
    <x-modal id="creature-delete-modal">
        <h3 class="title py-1">Delete creature</h3>
        <p class="text-center">
            Are you sure you want to delete <span id="creature-delete-name" class="font-semibold"></span>?
        </p>
        <x-slot:buttons>
            <button class="cancel_interactive px-5 py-2.5" onclick="closeModal('creature-delete-modal')">Cancel</button>
            <button class="interactive px-5 py-2.5" onclick="deleteCreature()">Delete</button>
        </x-slot:buttons>
    </x-modal>
@endsection
