@extends('layouts.app')
@section('title', 'Closed tasks and projects')
@section('content')
    <x-page-heading>Closed tasks and projects</x-page-heading>
    <p class="mb-3 print:hidden"><x-back-link :href="route('wh.tasks.index', [], false)">Task lists</x-back-link></p>
    <x-help class="mb-4 max-w-3xl">What the groups you look after have finished. The hours on it still count. Reopen something to put it back on the task lists, so that people can record hours on it again.</x-help>

    <x-card tone="amber" padding="sm" class="mb-4"><x-form-row as="form" method="GET" action="{{ route('wh.tasks.closed', [], false) }}" class="text-sm">
        {{-- :error="null": A filter: nothing in it is refused, and another form's errors are not its own (#215). --}}
        <x-field label="Group" type="select" name="group" :error="null">
            <option value="">All</option>
            @foreach ($groups as $group)
                <option value="{{ $group->id }}" @selected($picked?->id === $group->id)>{{ $group->label() }}</option>
            @endforeach
        </x-field>
        <x-field label="Words" type="search" name="q" :value="$words" :error="null" :old="false" />
        <x-button>Show</x-button>
        <x-button variant="secondary" :href="route('wh.tasks.closed', [], false)">Clear</x-button>
    </x-form-row></x-card>

    <x-section-heading id="completed-heading">Completed projects</x-section-heading>
    @if ($projects->isEmpty())
        <x-empty class="mb-6">No completed projects.</x-empty>
    @else
        <x-table class="mb-6" labelledby="completed-heading">
            <thead><tr><th>Project</th><th>Completed</th><th></th></tr></thead>
            <tbody>
                @foreach ($projects as $project)
                    <tr>
                        <td><span class="font-semibold">{{ $project->name }}</span><span class="block text-muted">{{ $project->group->label() }}</span></td>
                        <td>@date($project->completed_at)@if ($project->completedBy)<span class="block text-muted">by {{ $project->completedBy->name }}</span>@endif</td>
                        <td>
                            <form method="POST" action="{{ route('wh.projects.reopen', $project->id, false) }}">
                                @csrf
                                <input type="hidden" name="group" value="{{ $picked?->id }}">
                                <input type="hidden" name="q" value="{{ $words }}">
                                <x-button variant="secondary" size="sm">Reopen</x-button>
                            </form>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
    @endif

    <x-section-heading id="closed-heading">Closed tasks</x-section-heading>
    @if ($tasks->isEmpty())
        <x-empty>No closed tasks.</x-empty>
    @else
        <x-table labelledby="closed-heading">
            <thead><tr><th>Task</th><th>Closed</th><th></th></tr></thead>
            <tbody>
                @foreach ($tasks as $task)
                    <tr>
                        <td><span class="font-semibold">{{ $task->name }}</span>@if ($task->is_board) <x-badge kind="muted">Job</x-badge>@endif<span class="block text-muted">{{ $task->project->group->label() }} › {{ $task->project->name }}</span></td>
                        <td>@date($task->closed_at)@if ($task->closedBy)<span class="block text-muted">by {{ $task->closedBy->name }}</span>@endif</td>
                        <td>
                            @if ($task->project->completed_at !== null)
                                <span class="text-muted">Reopen its project first</span>
                            @else
                                <form method="POST" action="{{ $task->boardJob !== null ? route('wh.board.reopen', $task->boardJob->id, false) : route('wh.tasks.reopen', $task->id, false) }}">
                                    @csrf
                                    <input type="hidden" name="back" value="closed">
                                    <input type="hidden" name="group" value="{{ $picked?->id }}">
                                    <input type="hidden" name="q" value="{{ $words }}">
                                    <x-button variant="secondary" size="sm">Reopen</x-button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
        <div class="mt-4">{{ $tasks->links() }}</div>
    @endif
@endsection
