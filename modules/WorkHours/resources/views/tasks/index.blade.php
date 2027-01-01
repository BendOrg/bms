@extends('layouts.app')
@section('title', 'Task lists')
@section('content')
    <x-page-heading>Task lists</x-page-heading>

    <x-help class="mb-4 max-w-3xl">Each group keeps its projects and tasks here. Join any group you like: its members start projects, and its convenor closes tasks that are done. Anyone can add a task and record hours on it at once. Nobody has to approve anything. @canany(['record-own-hours', 'record-for-others']) <a href="{{ route('wh.record', [], false) }}" class="font-semibold">Record time</a>@endcanany</x-help>

    @if ($projectGroups->isNotEmpty() || $closesAny)
        <div class="mb-4 flex flex-wrap gap-2">
            @if ($projectGroups->isNotEmpty())
                @include('workhours::tasks._add-project')
            @endif
            @if ($closesAny)
                <x-button variant="secondary" size="sm" :href="route('wh.tasks.closed', [], false)">Closed tasks and projects</x-button>
            @endif
        </div>
    @endif

    @includeWhen($ownTasks->isNotEmpty(), 'workhours::tasks._own')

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
                @if ($join !== null && ! isset($join['memberships'][$part['group']->id]) && ! $part['group']->isCommittee())
                    <div class="mb-3 text-sm">@include('groups::partials.join', ['group' => $part['group']])</div>
                @endif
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
                                            <x-form-actions>
                                                <x-button size="sm">Add the task</x-button>
                                                <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                                            </x-form-actions>
                                        </form>
                                    </x-dialog>
                                @endif
                            </div>
                        </div>
                        @if ($project->openCount() === 0)
                            <x-empty>No open tasks.</x-empty>
                        @else
                            <x-table labelledby="project-{{ $project->id }}-heading">
                                <thead>
                                    <tr><th>Task</th><th>Status</th>@if ($canRecord || $part['closes'] || $canDecline)<th></th>@endif</tr>
                                </thead>
                                <tbody>
                                    @foreach ($project->tasks as $task)
                                        @include('workhours::tasks._row', ['task' => $task->setRelation('project', $project->setRelation('group', $part['group'])), 'error' => null, 'canClose' => $part['closes']])
                                    @endforeach
                                    @foreach ($project->boardTasks as $task)
                                        @include('workhours::tasks._job', ['task' => $task, 'actions' => $canRecord || $part['closes'] || $canDecline])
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
