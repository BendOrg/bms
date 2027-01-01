{{-- One job of the job board in its project's list (#445): shown, not managed, here. $task has its boardJob; $actions: the table has a column of buttons. JobRowComposer works out $mine. --}}
<tr>
    <td>
        <span class="font-semibold">{{ $task->name }}</span>
        @if ($task->boardJob->est_hours !== null || $task->boardJob->needed_by !== null)
            <span class="block text-muted">@if ($task->boardJob->est_hours !== null)About @hours($task->boardJob->est_hours) h. @endif @if ($task->boardJob->needed_by !== null)Needed by @date($task->boardJob->needed_by).@endif</span>
        @endif
    </td>
    <td>
        <x-badge>On the job board</x-badge>
        @if ($task->boardJob->isTaken())<span class="block text-muted">{{ $mine ? 'You have taken it' : 'Somebody has taken it' }}</span>@endif
        @can('use-board')
            <span class="mt-1 flex flex-wrap gap-2">@if ($mine)@include('workhours::tasks._record-button')@endif<x-button variant="secondary" size="sm" href="{{ route('wh.board.index', [], false) }}{{ $task->boardJob->isTaken() ? '' : '#job-'.$task->boardJob->id }}">Job board</x-button></span>
        @endcan
    </td>
    @if ($actions)<td></td>@endif
</tr>
