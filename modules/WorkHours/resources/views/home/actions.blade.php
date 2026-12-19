@if ($record)
    <x-action-tile :href="route('wh.record', [], false)" tone="orange" icon="plus" note="Add hours you did">Record time</x-action-tile>
@endif
@if ($board)
    <x-action-tile :href="route('wh.board.index', [], false)" tone="amber" icon="board" :note="$jobs">Job board</x-action-tile>
@endif
<x-action-tile :href="route('wh.tasks.index', [], false)" tone="teal" icon="list" note="Every group’s tasks">Task lists</x-action-tile>
@if ($paper)
    <x-action-tile :href="route('wh.paper.index', [], false)" tone="leaf" icon="printer" note="Log and enter sheets">Paper sheets</x-action-tile>
@endif
