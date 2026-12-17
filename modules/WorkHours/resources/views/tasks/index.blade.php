@extends('layouts.app')
@section('title', 'Task lists')
@section('content')
    <x-page-heading>Task lists</x-page-heading>
    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif
    @if ($errors->any())
        <x-flash kind="error">{{ $errors->first() }}</x-flash>
    @endif

    <x-help class="mb-4 max-w-3xl">Each group keeps its projects and tasks here. Anyone can add a task: it is listed at once, hours can be recorded on it, and the group's convenors are told so they can look at it. <a href="{{ route('wh.record', [], false) }}" class="font-semibold">Record time</a></x-help>

    @if ($unapproved->isNotEmpty())
        <x-section-heading tone="amber" id="unapproved-heading">Not yet approved</x-section-heading>
        <x-help class="mb-2">Hours on these tasks count already. Approve a task to record that a convenor looked at it, decline it with a note if it is not the group's work, or close it when the work is done.</x-help>
        <x-table labelledby="unapproved-heading">
            <thead>
                <tr><th>Group and project</th><th>Task</th><th>Status</th><th>Review</th></tr>
            </thead>
            <tbody>
                @foreach ($unapproved as $task)
                    @include('workhours::tasks._row', ['task' => $task, 'row' => 'review', 'error' => null, 'canManage' => true])
                @endforeach
            </tbody>
        </x-table>
    @endif

    @if ($managed->isNotEmpty())
        <x-card class="mt-6" tone="leaf">
            <form method="POST" action="{{ route('wh.projects.store', [], false) }}" class="flex flex-wrap items-end gap-3">
                @csrf
                <x-field type="select" name="group_id" label="Group" required :error="null">
                    @foreach ($managed as $group)
                        <option value="{{ $group->id }}" @selected((string) old('group_id') === (string) $group->id)>{{ $group->label() }}</option>
                    @endforeach
                </x-field>
                <x-field name="name" label="New project" required maxlength="120" :error="null" />
                <x-button>Add the project</x-button>
            </form>
        </x-card>
    @endif

    @if ($groups->count() > 1)
        <p class="mb-3 text-sm print:hidden"><x-link data-sections-toggle>Open all</x-link></p>
    @endif
    @forelse ($groups as $group)
        @php
            $groupProjects = $projects->get($group->id, collect());
            $managesGroup = $managedIds->contains($group->id);
            $taskCount = $groupProjects->sum(fn ($p) => $p->tasks->count());
        @endphp
        <x-collapsible-section id="group-{{ $group->id }}" :summary="$groupProjects->count().' '.Str::plural('project', $groupProjects->count()).', '.$taskCount.' open '.Str::plural('task', $taskCount)">
        <x-slot:heading>{{ $group->label() }}</x-slot:heading>
        @if ($groupProjects->isEmpty())
            <x-empty>No projects yet.</x-empty>
        @endif
        @foreach ($groupProjects as $project)
            <x-card class="mb-4" padding="sm" id="project-{{ $project->id }}">
                <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                    <x-card-title level="3" id="project-{{ $project->id }}-heading">{{ $project->name }}</x-card-title>
                    @if ($managesGroup)
                        <form method="POST" action="{{ route('wh.projects.complete', $project->id, false) }}">
                            @csrf
                            <x-button variant="secondary" size="sm">Complete the project</x-button>
                        </form>
                    @endif
                </div>
                @if ($project->tasks->isEmpty())
                    <x-empty>No open tasks.</x-empty>
                @else
                    <x-table labelledby="project-{{ $project->id }}-heading">
                        <thead>
                            <tr><th>Task</th><th>Status</th>@if ($managesGroup)<th>Review</th>@endif</tr>
                        </thead>
                        <tbody>
                            @foreach ($project->tasks as $task)
                                @include('workhours::tasks._row', ['task' => $task->setRelation('project', $project->setRelation('group', $group)), 'row' => 'task', 'error' => null, 'canManage' => $managesGroup])
                            @endforeach
                        </tbody>
                    </x-table>
                @endif
                @if ($canAdd)
                    <form method="POST" action="{{ route('wh.projects.tasks.store', $project->id, false) }}" class="mt-3 flex flex-wrap items-end gap-3">
                        @csrf
                        <x-field name="name" label="Add a task" required maxlength="160" :error="null" :old="false" />
                        <x-field name="scope" label="Scope (optional)" maxlength="400" placeholder="For example: not the planted windbreak strip" wrapper="flex-1" full :error="null" :old="false" />
                        <x-button variant="secondary">Add the task</x-button>
                    </form>
                @endif
            </x-card>
        @endforeach
        </x-collapsible-section>
    @empty
        <x-empty>No group has a project yet.</x-empty>
    @endforelse

    @include('workhours::tasks._declined')
@endsection
