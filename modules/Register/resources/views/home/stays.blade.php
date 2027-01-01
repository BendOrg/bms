@foreach ($confirm as $stay)
    <x-todo-line :href="route('register.lots.show', $stay->household->lot_id, false).'#stay-'.$stay->id">{{ $stay->contact->name }} recorded a stay at your Lot {{ $stay->household->lot->lot_no }}. Is it right?</x-todo-line>
@endforeach
@foreach ($ended as $stay)
    <x-todo-line :href="route('register.lots.show', $stay->household->lot_id, false).'#stay-'.$stay->id">Has {{ $stay->contact->name }} left your Lot {{ $stay->household->lot->lot_no }}? The stay was to end on @date($stay->expected_until).</x-todo-line>
@endforeach
