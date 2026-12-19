@foreach ($tasks as $line)
    <x-waiting-line :href="route('wh.tasks.index', [], false)" :count="$line['count']">{{ $line['group']->label() }} · tasks to approve</x-waiting-line>
@endforeach
@if ($sheets > 0)
    <x-waiting-line :href="route('wh.paper.index', [], false)" :count="$sheets">Paper sheets to enter</x-waiting-line>
@endif
@if ($jobs > 0)
    <x-waiting-line :href="route('wh.board.index', [], false)" :count="$jobs">Board jobs to check</x-waiting-line>
@endif
