@foreach ($lines as $line)
    <x-waiting-line :href="route('groups.show', $line['group'], false)" :count="$line['count']">{{ $line['group']->label() }} · join requests</x-waiting-line>
@endforeach
