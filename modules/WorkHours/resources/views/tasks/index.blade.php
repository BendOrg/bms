@extends('layouts.app')
@section('title', 'Task lists')
@section('content')
    <x-page-heading>Task lists</x-page-heading>

    <x-help class="mb-4 max-w-3xl">Each group keeps its projects and tasks here. Anyone can add a task: it is listed at once, hours can be recorded on it, and the group's convenors (or, with none, its members) are told so they can look at it. <a href="{{ route('wh.record', [], false) }}" class="font-semibold">Record time</a></x-help>

    @if ($projectGroups->isNotEmpty())
        <div class="mb-4 flex flex-wrap gap-2">
            <x-dialog id="add-project" title="Add a project" trigger="Add a project" button>
                <form method="POST" action="{{ route('wh.projects.store', [], false) }}" class="flex flex-col gap-3">
                    @csrf
                    <input type="hidden" name="dialog" value="add-project">
                    <x-field type="select" name="group_id" label="Group" required full :returned="old('dialog') === 'add-project'">
                        @foreach ($projectGroups as $group)
                            <option value="{{ $group->id }}" @selected(old('dialog') === 'add-project' && (string) old('group_id') === (string) $group->id)>{{ $group->label() }}</option>
                        @endforeach
                    </x-field>
                    <x-field name="name" label="New project" required maxlength="120" full :returned="old('dialog') === 'add-project'" />
                    <x-form-actions>
                        <x-button size="sm">Add the project</x-button>
                        <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                    </x-form-actions>
                </form>
            </x-dialog>
        </div>
    @endif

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

    @if ($groups->count() > 1)
        <p class="mb-3 print:hidden"><x-button type="button" variant="secondary" size="sm" data-sections-toggle>Open all</x-button></p>
    @endif
    @forelse ($groups as $group)
        @php
            $groupProjects = $projects->get($group->id, collect());
            $managesGroup = $managedIds->contains($group->id);
            $taskCount = $groupProjects->sum(fn ($p) => $p->tasks->count());
        @endphp
        <x-collapsible-section id="group-{{ $group->id }}" :summary="$groupProjects->count().' '.Str::plural('project', $groupProjects->count()).', '.$taskCount.' open '.Str::plural('task', $taskCount)">
        <x-slot:heading>{{ $group->label() }}</x-slot:heading>
        @foreach ($groupProjects as $project)
            <x-card class="mb-4" padding="sm" id="project-{{ $project->id }}">
                <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                    <x-card-title level="3" id="project-{{ $project->id }}-heading">{{ $project->name }}</x-card-title>
                    <div class="flex flex-wrap items-center gap-2">
                        @if ($canAdd)
                            {{-- A form each project would repeat sits behind a button, in a pop-up (#384). A refused task
                                 opens its pop-up again, with what was typed and the error. --}}
                            <x-dialog id="add-task-{{ $project->id }}" title="Add a task to “{{ $project->name }}”" trigger="Add a task" button>
                                <form method="POST" action="{{ route('wh.projects.tasks.store', $project->id, false) }}" class="flex flex-col gap-3">
                                    @csrf
                                    <input type="hidden" name="dialog" value="add-task-{{ $project->id }}">
                                    <x-field name="name" label="Task" required maxlength="160" full :returned="old('dialog') === 'add-task-'.$project->id" />
                                    <x-field name="scope" label="Scope (optional)" maxlength="400" placeholder="For example: not the planted windbreak strip" full :returned="old('dialog') === 'add-task-'.$project->id" />
                                    <x-form-actions>
                                        <x-button size="sm">Add the task</x-button>
                                        <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                                    </x-form-actions>
                                </form>
                            </x-dialog>
                        @endif
                        @if ($managesGroup)
                            <form method="POST" action="{{ route('wh.projects.complete', $project->id, false) }}">
                                @csrf
                                <x-button variant="secondary" size="sm">Complete the project</x-button>
                            </form>
                        @endif
                    </div>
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
            </x-card>
        @endforeach
        </x-collapsible-section>
    @empty
        <x-empty>No group has a project yet.</x-empty>
    @endforelse

    @include('workhours::tasks._declined')
@endsection
