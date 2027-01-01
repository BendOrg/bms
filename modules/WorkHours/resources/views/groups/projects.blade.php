{{-- Slot groups.group: the group's open projects and their open tasks, as on Task lists (#417). Whoever may manage
     the group's tasks adds and renames projects here, and whoever may close its tasks completes them; the forms send back=group to come back to this page. --}}
<x-card class="mb-6 max-w-3xl" id="projects">
    <x-section-heading id="projects-heading">Projects</x-section-heading>
    @if ($managesGroup || $closesGroup)
        <div class="mb-3 flex flex-wrap gap-2">
            @if ($managesGroup)
            <x-dialog id="add-project" title="Add a project to {{ $group->name }}" trigger="Add a project" button>
                <form method="POST" action="{{ route('wh.projects.store', [], false) }}" class="flex flex-col gap-3">
                    @csrf
                    <input type="hidden" name="dialog" value="add-project">
                    <input type="hidden" name="back" value="group">
                    <input type="hidden" name="group_id" value="{{ $group->id }}">
                    <x-field name="name" label="New project" required maxlength="120" full :returned="old('dialog') === 'add-project'" />
                    <x-form-actions>
                        <x-button size="sm">Add the project</x-button>
                        <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                    </x-form-actions>
                </form>
            </x-dialog>
            @endif
            @if ($closesGroup)
                <x-button variant="secondary" size="sm" :href="route('wh.tasks.closed', ['group' => $group->id], false)">Closed tasks and projects</x-button>
            @endif
        </div>
    @endif

    @forelse ($projects as $project)
        <x-card class="mb-4" padding="sm" id="project-{{ $project->id }}">
            <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                <x-card-title level="3" id="project-{{ $project->id }}-heading">{{ $project->name }}</x-card-title>
                <div class="flex flex-wrap items-center gap-2">
                    @if ($canAdd)
                        <x-dialog id="add-task-{{ $project->id }}" title="Add a task to “{{ $project->name }}”" trigger="Add a task" button>
                            <form method="POST" action="{{ route('wh.projects.tasks.store', $project->id, false) }}" class="flex flex-col gap-3">
                                @csrf
                                <input type="hidden" name="dialog" value="add-task-{{ $project->id }}">
                                <input type="hidden" name="back" value="group">
                                <x-field name="name" label="Task" required maxlength="160" full :returned="old('dialog') === 'add-task-'.$project->id" />
                                <x-form-actions>
                                    <x-button size="sm">Add the task</x-button>
                                    <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                                </x-form-actions>
                            </form>
                        </x-dialog>
                    @endif
                    @if ($managesGroup)
                        <x-dialog id="rename-project-{{ $project->id }}" title="Rename “{{ $project->name }}”" trigger="Rename" button>
                            <form method="POST" action="{{ route('wh.projects.rename', $project->id, false) }}" class="flex flex-col gap-3">
                                @csrf
                                <input type="hidden" name="dialog" value="rename-project-{{ $project->id }}">
                                <input type="hidden" name="back" value="group">
                                <x-field name="name" label="Name" required maxlength="120" full :value="old('dialog') === 'rename-project-'.$project->id ? old('name') : $project->name" :returned="old('dialog') === 'rename-project-'.$project->id" />
                                <x-help>The project keeps its tasks and hours; only its name changes, in every period.</x-help>
                                <x-form-actions>
                                    <x-button size="sm">Rename the project</x-button>
                                    <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                                </x-form-actions>
                            </form>
                        </x-dialog>
                    @endif
                    @if ($closesGroup)
                        {{-- Completing hides the project and its tasks everywhere, so a pop-up says so first (#452). --}}
                        <x-dialog id="complete-project-{{ $project->id }}" title="Complete “{{ $project->name }}”?" trigger="Complete the project" button>
                            <form method="POST" action="{{ route('wh.projects.complete', $project->id, false) }}" class="flex flex-col gap-3">
                                @csrf
                                <input type="hidden" name="dialog" value="complete-project-{{ $project->id }}">
                                <input type="hidden" name="back" value="group">
                                <p>Complete a project when all its work is done. It leaves the lists{{ $project->openCount() > 0 ? ', together with its '.trans_choice(':count open task|:count open tasks', $project->openCount()) : '' }}, and nobody can record hours on it after that. The hours on it still count, and you can reopen it under “Closed tasks and projects”.</p>
                                <x-form-actions>
                                    <x-button size="sm">Complete the project</x-button>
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
                        <tr><th>Task</th><th>Status</th>@if ($canRecord || $closesGroup || $canDecline)<th></th>@endif</tr>
                    </thead>
                    <tbody>
                        @foreach ($project->tasks as $task)
                            @include('workhours::tasks._row', ['task' => $task->setRelation('project', $project->setRelation('group', $group)), 'row' => 'task', 'error' => null, 'canClose' => $closesGroup])
                        @endforeach
                        @foreach ($project->boardTasks as $task)
                            @include('workhours::tasks._job', ['task' => $task, 'actions' => $canRecord || $closesGroup || $canDecline])
                        @endforeach
                    </tbody>
                </x-table>
            @endif
        </x-card>
    @empty
        <x-empty>This group has no open projects.</x-empty>
    @endforelse
</x-card>
