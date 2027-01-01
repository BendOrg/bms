@extends('layouts.app')
@section('title', 'Record time')
{{-- A line's own problems show on that line. --}}
@section('flash-except', implode(',', array_filter(array_keys($errors->getMessages()), fn ($key) => str_starts_with($key, 'lines.'))))
@section('content')
    <x-page-heading>Record time</x-page-heading>
    @if ($errors->has('lines.*'))
        <x-flash kind="error">Nothing is saved yet. Look at the {{ count($lines) === 1 ? 'line' : 'lines' }} marked below, then record the hours again.</x-flash>
    @endif

    <x-help class="mb-4 max-w-3xl">Pick the task, then add a line for each day you worked on it. Dates from @dateLong($earliest) to today can be recorded, and at most {{ $maxHours }} hours for one day. You can record on any group's task. If you're not in the group yet, that makes you a member from that day.@if ($projectGroups->isNotEmpty()) Is the project missing? Add it first.@else Is the project missing? <x-link href="{{ route('groups.index', [], false) }}">Join the group</x-link> to add it here.@endif</x-help>
    <div class="mb-4 flex flex-wrap items-start gap-2">
        @if ($projectGroups->isNotEmpty())
            @include('workhours::tasks._add-project', ['back' => 'record'])
        @endif
        {{-- Your own sheet, to fill in by hand (#478). --}}
        <x-button variant="secondary" size="sm" :href="route('wh.paper.print', [], false).'?person='.$person->id">Print a paper sheet</x-button>
    </div>

    <x-card tone="leaf">
        <form method="POST" action="{{ route('wh.record.store', [], false) }}" data-submit-once enctype="multipart/form-data" class="flex flex-col gap-4">
            @csrf
            {{-- What the hours were for comes first, its steps always in view; then a line for each day, with its hours and note (#417, #466). --}}
            <x-form-row>
                <x-field type="select" id="task_id" name="task_id" label="Task" required wrapper="min-w-0 flex-1" full class="min-w-0 max-w-full" data-picker="Group|Team|Project|Task" :data-picker-extra="$newTasks" :data-picker-value="$pickedTask">
                    <option value="">Pick a task</option>
                    @foreach ($groups->reject(fn ($shown) => $shown->isCommittee()) as $group)
                        @if ($projects->get($group->id, collect())->contains(fn ($project) => $project->tasks->isNotEmpty()))
                            <optgroup label="{{ $group->label() }}">
                                @foreach ($projects->get($group->id, collect()) as $project)
                                    @foreach ($project->tasks as $task)
                                        <option value="{{ $taskValues[$task->id] }}" data-steps="{{ $taskSteps[$task->id] }}" @selected($pickedTask === $taskValues[$task->id])>{{ $group->label() }} › {{ $project->name }} › {{ $task->name }}{{ $task->is_board ? $ownJob : '' }}</option>
                                    @endforeach
                                @endforeach
                            </optgroup>
                        @endif
                    @endforeach
                    <option value="new" @selected(old('task_id') === 'new')>Something not on the list</option>
                </x-field>
            </x-form-row>

            {{-- With the script, the project is picked in the task steps and this shows only for a new task (#417). --}}
            <x-fieldset legend="Something not on the list" :stack="false" data-reveal-for="task_id" data-reveal-prefix="new">
                <x-help class="mb-2">Only for "Something not on the list": name the task. It is listed at once.</x-help>
                <x-form-row>
                    <div class="min-w-0" data-hidden-with-picker="task_id">
                    <x-field type="select" name="project_id" label="Project" needed="for a new task" wrapper="min-w-0" class="min-w-0 max-w-full">
                        <option value="">Pick a project</option>
                        @foreach ($groups->reject(fn ($shown) => $shown->isCommittee()) as $group)
                            <optgroup label="{{ $group->label() }}">
                                @foreach ($projects->get($group->id, collect()) as $project)
                                    <option value="{{ $project->id }}" @selected((string) old('project_id') === (string) $project->id)>{{ $project->name }}</option>
                                @endforeach
                            </optgroup>
                        @endforeach
                    </x-field>
                    </div>
                    <x-field name="new_task_name" label="New task" needed="for a new task" maxlength="160" wrapper="min-w-0 grow basis-full sm:basis-0" full />
                </x-form-row>
            </x-fieldset>

            <div data-repeat data-repeat-max="{{ $maxLines }}" class="flex flex-col gap-3">
                <x-help id="note-hint">Don't name people in a note; it stays after they leave.</x-help>
                @foreach ($lines as $n => $people)
                    @include('workhours::record._line', ['n' => $n, 'at' => "lines.{$n}", 'position' => $loop->iteration, 'lineCount' => count($lines), 'day' => $today->toDateString()] + $people)
                @endforeach
                {{-- Copied for each "Add more". Its date starts empty, so a day is always chosen; without the script there is one line. --}}
                <template data-repeat-template>@include('workhours::record._line', ['n' => '__LINE__', 'at' => 'lines.__LINE__', 'position' => '', 'lineCount' => 2, 'day' => null] + $blankLine)</template>
                <x-button type="button" variant="secondary" size="lg" class="w-full" data-repeat-add hidden>Add more</x-button>
            </div>

            @if ($hasJobs)
                {{-- With the script this shows only while a job is picked. --}}
                <x-fieldset legend="Your job" class="min-w-0" data-reveal-for="task_id" data-reveal-prefix="job:">
                    <x-checkbox name="job_completed" value="1" class="font-semibold" aria-describedby="job-completed-help" :checked="(bool) old('job_completed')">Job completed</x-checkbox>
                    <x-help id="job-completed-help">Tick this with your last hours. The job is then finished on the last day you worked on it, and leaves the job board.</x-help>
                    <x-field type="file" name="photo" label="Photo of the finished job (optional, up to 5 MB)" accept="image/jpeg,image/png,image/webp,image/heic" wrapper="min-w-0" full />
                </x-fieldset>
            @endif

            <div><x-button>Record the hours</x-button></div>
        </form>
    </x-card>

    <x-section-heading id="recent-heading">Recent entries</x-section-heading>
    @if ($totals !== [])
        @include('workhours::record._totals')
    @endif
    <x-help class="mb-2">Entries from @dateLong($earliest) that you did, entered, or that count for you. Edit a wrong one, or withdraw it if the work wasn't done. The old entry stays here, marked withdrawn.</x-help>
    @if ($entries->isEmpty())
        <x-empty>No entries yet.</x-empty>
    @else
        <x-table labelledby="recent-heading">
            <thead>
                <tr><th>Date</th><th>Task</th><th>Hours</th><th>Who</th><th></th></tr>
            </thead>
            <tbody>
                @foreach ($entries as $entry)
                    <tr @class(['text-muted' => $entry->withdrawn_at !== null])>
                        <td class="whitespace-nowrap">@date($entry->work_date)</td>
                        <x-struck :when="$entry->withdrawn_at !== null"><x-workhours::task-lines :task="$entry->task" :note="$entry->noteBesideTask()" /></x-struck>
                        <x-struck :when="$entry->withdrawn_at !== null" class="tabular-nums">@hours($entry->hours)</x-struck>
                        <td>
                            {{ $entry->worker->name }}
                            @if ($entry->credit_contact_id !== $entry->worker_contact_id)
                                <span class="text-muted">(counts for {{ $entry->creditTo->name }})</span>
                            @endif
                        </td>
                        <td>
                            @if ($entry->withdrawn_at !== null)
                                <x-badge>Withdrawn</x-badge> {{ $entry->withdrawal_reason }}
                            @else
                                <div class="flex gap-2">
                                @can('correct-wh-entry', $entry)<x-workhours::correct-entry :entry="$entry" :reason="$entry->is_asked" back="record" />@endcan
                                @can('withdraw-entry', $entry)
                                <x-dialog id="withdraw-entry-{{ $entry->id }}" title="Withdraw the entry of {{ $entry->worker->name }}" trigger="Withdraw" button>
                                    <form method="POST" action="{{ route('wh.entries.withdraw', $entry->id, false) }}" class="flex flex-col gap-3">
                                        @csrf
                                        <input type="hidden" name="dialog" value="withdraw-entry-{{ $entry->id }}">
                                        <x-field name="reason" personal-note required maxlength="255" label="Why" full :returned="old('dialog') === 'withdraw-entry-'.$entry->id" />
                                        <x-form-actions>
                                            <x-button size="sm">Withdraw</x-button>
                                            <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                                        </x-form-actions>
                                    </form>
                                </x-dialog>
                                @endcan
                                </div>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
    @endif
@endsection
