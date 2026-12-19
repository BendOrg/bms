@foreach ($groups as $group)
    <x-todo-line :href="route('groups.show', $group, false)">Your request to join {{ $group->label() }} is waiting.</x-todo-line>
@endforeach
