@extends('layouts.app')
@section('title', 'Task lists')
@section('content')
    <x-page-heading>Task lists</x-page-heading>

    <x-help class="mb-4 max-w-3xl">Each group keeps its projects and tasks here. Anyone can add a task: it is listed at once, hours can be recorded on it, and the group's convenors (or, with none, its members) are told so they can look at it. @canany(['record-own-hours', 'record-for-others']) <a href="{{ route('wh.record', [], false) }}" class="font-semibold">Record time</a>@endcanany</x-help>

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

    @if (count($heads) > 1)
        <p class="mb-3 print:hidden"><x-button type="button" variant="secondary" size="sm" data-sections-toggle>Open all</x-button></p>
    @endif
    @forelse ($heads as $box)
        <x-collapsible-section id="group-{{ $box['head']->id }}" :summary="trans_choice(':count project|:count projects', $box['projectCount']).', '.trans_choice(':count open task|:count open tasks', $box['taskCount'])">
        <x-slot:heading>{{ $box['head']->name }}</x-slot:heading>
        <div class="flex flex-col gap-3">
        @foreach ($box['groups'] as $part)
            {{-- A fold per group in the box, named on its own: the box names the head (#417). --}}
            <x-fold-card :id="$part['own'] ? null : 'group-'.$part['group']->id">
                <x-slot:summary>
                    <span class="font-semibold">{{ $part['own'] ? 'On the group itself' : $part['group']->name }}</span>
                    <span class="text-muted text-sm">{{ trans_choice(':count project|:count projects', $part['projects']->count()) }}, {{ trans_choice(':count open task|:count open tasks', $part['taskCount']) }}</span>
                </x-slot:summary>
                @foreach ($part['projects'] as $project)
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
                                @if ($part['manages'])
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
                                    <tr><th>Task</th><th>Status</th>@if ($part['manages'])<th>Review</th>@endif</tr>
                                </thead>
                                <tbody>
                                    @foreach ($project->tasks as $task)
                                        @include('workhours::tasks._row', ['task' => $task->setRelation('project', $project->setRelation('group', $part['group'])), 'row' => 'task', 'error' => null, 'canManage' => $part['manages']])
                                    @endforeach
                                </tbody>
                            </x-table>
                        @endif
                    </x-card>
                @endforeach
            </x-fold-card>
        @endforeach
        </div>
        </x-collapsible-section>
    @empty
        <x-empty>No group has a project yet.</x-empty>
    @endforelse

    @include('workhours::tasks._declined')
@endsection
