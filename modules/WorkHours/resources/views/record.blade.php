@extends('layouts.app')
@section('title', 'Record time')
@section('flash-except', 'doubles')
@section('content')
    <x-page-heading>Record time</x-page-heading>
    @if ($errors->has('doubles'))
        <x-flash kind="error">
            <p class="font-semibold">This line may already be recorded:</p>
            <ul class="ml-5 list-disc">
                @foreach ($errors->get('doubles') as $reason)
                    <li>{{ $reason }}</li>
                @endforeach
            </ul>
            @if ($errors->has('hours'))
                <p class="mt-1">The day would have more hours than allowed, so change the hours, or withdraw a wrong line first.</p>
            @else
                <p class="mt-1">If these are not doubles, tick "These are not doubles" below and record the hours again.</p>
            @endif
        </x-flash>
    @endif

    <x-help class="mb-4 max-w-3xl">Record the hours you worked, one line per day and task. Dates from @dateLong($earliest) to today can be recorded, and at most {{ $maxHours }} hours for one day. The list shows the tasks of your own groups.</x-help>
    @if (! $forOthers && $groups->isEmpty())
        <x-help class="mb-4 max-w-3xl">You are not a member of any group yet, so there is no task to record on. Ask to join a group on <x-link href="{{ route('register.me', [], false) }}">My details</x-link>.</x-help>
    @endif

    <x-card tone="leaf">
        <form method="POST" action="{{ route('wh.record.store', [], false) }}" data-submit-once class="flex flex-col gap-4">
            @csrf
            {{-- What the hours were for comes first, its steps always in view; then the day, the hours and the note (#417). --}}
            <x-form-row>
                <x-field type="select" id="task_id" name="task_id" label="Task" required wrapper="min-w-0 flex-1" full class="min-w-0 max-w-full" data-picker="Group|Team|Project|Task" :data-picker-extra="$newTasks" :data-picker-value="$pickedTask">
                    <option value="">Pick a task</option>
                    @foreach ($groups->reject(fn ($shown) => $shown->isCommittee()) as $group)
                        @if ($projects->get($group->id, collect())->contains(fn ($project) => $project->tasks->isNotEmpty()))
                            <optgroup label="{{ $group->label() }}">
                                @foreach ($projects->get($group->id, collect()) as $project)
                                    @foreach ($project->tasks as $task)
                                        <option value="{{ $task->id }}" data-steps="{{ $taskSteps[$task->id] }}" @selected((string) old('task_id') === (string) $task->id)>{{ $group->label() }} › {{ $project->name }} › {{ $task->name }}</option>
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
                <x-help class="mb-2">Only for "Something not on the list": name the task. It is listed at once and the group's convenors are told.</x-help>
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
                    <x-field name="new_task_name" label="New task" needed="for a new task" maxlength="160" />
                    <x-field name="new_task_scope" label="Scope (optional)" maxlength="400" wrapper="flex-1" full />
                </x-form-row>
            </x-fieldset>

            <x-form-row>
                <x-field type="date" name="work_date" label="Date" required min="{{ $earliest->toDateString() }}" max="{{ $today->toDateString() }}" :value="$today->toDateString()" />
                <x-field type="number" name="hours" label="Hours" required min="0.01" max="{{ $maxHours }}" step="0.01" />
                <x-field name="note" personal-note label="Note (optional)" maxlength="255" wrapper="min-w-0 flex-1" full />
            </x-form-row>

            <x-form-row>
                @if ($forOthers)
                    <x-field type="select" name="worker_contact_id" label="Who did the work" wrapper="min-w-0" class="min-w-0 max-w-full">
                        <option value="">I did</option>
                        @foreach ($workers as $worker)
                            <option value="{{ $worker->id }}" @selected((string) old('worker_contact_id') === (string) $worker->id)>{{ $worker->name }}</option>
                        @endforeach
                    </x-field>
                @endif
                @if ($countsFor->isNotEmpty())
                    <x-field type="select" name="credit_contact_id" label="These hours count for someone else" wrapper="min-w-0" class="min-w-0 max-w-full">
                        <option value="">No, they count for {{ $forOthers ? 'the person who did the work' : 'me' }}</option>
                        @foreach ($countsFor as $other)
                            <option value="{{ $other->id }}" @selected((string) old('credit_contact_id') === (string) $other->id)>{{ $other->name }}</option>
                        @endforeach
                    </x-field>
                @endif
            </x-form-row>

            @if ($carryChoices !== [])
                <div>
                    <x-field type="select" name="count_in_period" label="Count these hours in" wrapper="min-w-0" class="min-w-0 max-w-full">
                        @foreach ($carryChoices as $choice)
                            @php($isThis = $choice->key() === $thisPeriod->key())
                            <option value="{{ $isThis ? '' : $choice->key() }}" @selected((string) old('count_in_period') === ($isThis ? '' : $choice->key()))>
                                {{ $isThis ? 'The period the work was done in' : $choice->label() }}
                            </option>
                        @endforeach
                    </x-field>
                    <x-help class="mt-1 max-w-xl">Another period only moves where the hours count. The date stays as worked.</x-help>
                </div>
            @endif

            @if ($errors->has('doubles') && ! $errors->has('hours'))
                <x-checkbox name="not_a_double" value="1" class="text-sm font-semibold">These are not doubles</x-checkbox>
            @endif

            <div><x-button>Record the hours</x-button></div>
        </form>
    </x-card>

    <x-section-heading id="recent-heading">Recent entries</x-section-heading>
    <x-help class="mb-2">Entries from @dateLong($earliest) that you did, entered, or that count for you. A wrong entry is withdrawn with a reason and recorded again; it stays here, marked withdrawn.</x-help>
    @if ($entries->isEmpty())
        <x-empty>No entries yet.</x-empty>
    @else
        <x-table labelledby="recent-heading">
            <thead>
                <tr><th>Date</th><th>Task</th><th>Hours</th><th>Who</th><th>Note</th><th>Withdraw</th></tr>
            </thead>
            <tbody>
                @foreach ($entries as $entry)
                    <tr @class(['text-muted' => $entry->withdrawn_at !== null])>
                        <td class="whitespace-nowrap">@date($entry->work_date)</td>
                        <x-struck :when="$entry->withdrawn_at !== null">{{ $entry->task->project->group->label() }}: {{ $entry->task->project->name }}: {{ $entry->task->name }}</x-struck>
                        <x-struck :when="$entry->withdrawn_at !== null" class="tabular-nums">@hours($entry->hours)</x-struck>
                        <td>
                            {{ $entry->worker->name }}
                            @if ($entry->credit_contact_id !== $entry->worker_contact_id)
                                <span class="text-muted">(counts for {{ $entry->creditTo->name }})</span>
                            @endif
                        </td>
                        <x-struck :when="$entry->withdrawn_at !== null">{{ $entry->note }}</x-struck>
                        <td>
                            @if ($entry->withdrawn_at !== null)
                                <x-badge>Withdrawn</x-badge> {{ $entry->withdrawal_reason }}
                            @elsecan('withdraw-entry', $entry)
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
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
    @endif
@endsection
