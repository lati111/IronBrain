@props([
    'name',
    'title',
    'render_method',
    'create_method',
    'cls' => '',
])

{{--| A modal with a searchable list beside the details of what is picked, its ids starting with the name |--}}
<x-modal id="{{$name}}-modal">
    <h3 class="title py-1">{{$title}}</h3>
    <div class="template-modal {{$cls}}">
        <div class="template-list-pane">
            <div class="flex items-center gap-2 p-2 border-b">
                <input id="{{$name}}-search" type="search" class="underlined flex-1 min-w-0" placeholder="Search {{$name}}s..."
                       oninput="{{$render_method}}" autocomplete="off">
                <button type="button" class="interactive px-2 whitespace-nowrap" onclick="{{$create_method}}" dusk="{{$name}}-create">+ New</button>
            </div>
            <ul id="{{$name}}-list" class="template-list"></ul>
        </div>
        <div id="{{$name}}-detail" class="template-detail-pane"></div>
    </div>
</x-modal>
