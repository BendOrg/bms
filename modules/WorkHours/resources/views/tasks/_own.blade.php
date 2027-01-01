{{-- The open tasks the viewer has recorded hours on, the latest first, in a panel at the top of Task lists (#472).
     It starts open, for easy access. Needs $ownTasks and $canRecord. --}}
<x-collapsible-section id="own-tasks" tone="teal" open :summary="trans_choice(':count open task|:count open tasks', $ownTasks->count())">
    <x-slot:heading id="own-tasks-heading">Tasks you've worked on</x-slot:heading>
    <x-help class="mb-2"><x-icon name="star" class="mr-1 inline size-4 align-[-0.2em] text-primary-edge" />These have a star in the lists below.</x-help>
    <x-table labelledby="own-tasks-heading">
        <thead><tr><th>Task</th><th>Last worked</th>@if ($canRecord)<th></th>@endif</tr></thead>
        <tbody>
            @foreach ($ownTasks as $task)
                <tr>
                    <td><span class="block text-xs text-muted">{{ $task->place() }}</span><span class="font-semibold">{{ $task->name }}</span></td>
                    <td>@date($task->last_worked)</td>
                    @if ($canRecord)
                        <td>@include('workhours::tasks._record-button')</td>
                    @endif
                </tr>
            @endforeach
        </tbody>
    </x-table>
</x-collapsible-section>
