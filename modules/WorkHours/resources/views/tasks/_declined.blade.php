{{-- Declined tasks, for whoever may put one back on the list (#199). --}}
@if ($declined->isNotEmpty())
    <x-section-heading id="declined-heading">Declined tasks</x-section-heading>
    <x-help class="mb-2 max-w-3xl">Hours on a declined task do not count, in any period. Putting a task back makes them count again.</x-help>
    <x-table labelledby="declined-heading">
        <thead><tr><th>Task</th><th>Declined</th><th></th></tr></thead>
        <tbody>
            @foreach ($declined as $task)
                <tr>
                    <td><span class="font-semibold">{{ $task->name }}</span><span class="block text-bend-soft">{{ $task->project->group->label() }} › {{ $task->project->name }}</span></td>
                    <td>@date($task->declined_at)@if ($task->note)<span class="block text-bend-soft">{{ $task->note }}</span>@endif</td>
                    <td>
                        <form method="POST" action="{{ route('wh.tasks.reinstate', $task->id, false) }}">
                            @csrf
                            <x-button variant="secondary" size="sm">Put back on the list</x-button>
                        </form>
                    </td>
                </tr>
            @endforeach
        </tbody>
    </x-table>
@endif
