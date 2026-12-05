@extends('layouts.app')
@section('title', 'Record time')
@section('content')
    <x-page-heading>Record time</x-page-heading>
    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif
    @if ($errors->has('doubles'))
        <div class="mb-4 rounded-lg border-l-4 border-bend-orange-bright bg-bend-peach px-3.5 py-2.5 text-sm text-bend-ink">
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
        </div>
    @elseif ($errors->any())
        <x-flash warn>{{ $errors->first() }}</x-flash>
    @endif

    <p class="mb-4 max-w-3xl text-sm text-bend-soft">Record the hours you worked, one line per day and task. Dates from {{ $earliest->format('j F Y') }} to today can be recorded, and at most {{ $maxHours }} hours for one day.</p>

    <x-card tone="leaf">
        <form method="POST" action="/work-hours/record" class="flex flex-col gap-4">
            @csrf
            <div class="flex flex-wrap items-end gap-3">
                <x-input type="date" name="work_date" label="Date" required min="{{ $earliest->toDateString() }}" max="{{ $today->toDateString() }}" :value="old('work_date', $today->toDateString())" :error="$errors->first('work_date')" />
                <x-input type="number" name="hours" label="Hours" required min="0.01" max="{{ $maxHours }}" step="0.01" :value="old('hours')" :error="$errors->first('hours')" />
                <x-input type="select" name="task_id" label="Task" required wrapper="min-w-0 flex-1" full class="min-w-0 max-w-full" :error="$errors->first('task_id')">
                    <option value="">Pick a task</option>
                    @foreach ($groups as $group)
                        @foreach ($projects->get($group->id) as $project)
                            @if ($project->tasks->isNotEmpty())
                                <optgroup label="{{ $group->label() }}: {{ $project->name }}">
                                    @foreach ($project->tasks as $task)
                                        <option value="{{ $task->id }}" @selected((string) old('task_id') === (string) $task->id)>{{ $task->name }}</option>
                                    @endforeach
                                </optgroup>
                            @endif
                        @endforeach
                    @endforeach
                    @if ($person !== null)
                        <option value="new" @selected(old('task_id') === 'new')>Something not on the list</option>
                    @endif
                </x-input>
            </div>

            @if ($person !== null)
                <fieldset class="rounded-lg border border-bend-line p-3">
                    <legend class="px-1 text-sm font-semibold">Something not on the list</legend>
                    <p class="mb-2 text-sm text-bend-soft">Only when you picked "Something not on the list": choose the group's project and name the task. It is listed at once and the group's convenors are told.</p>
                    <div class="flex flex-wrap items-end gap-3">
                        <x-input type="select" name="project_id" label="Project" wrapper="min-w-0" class="min-w-0 max-w-full" :error="$errors->first('project_id')">
                            <option value="">Pick a project</option>
                            @foreach ($groups as $group)
                                <optgroup label="{{ $group->label() }}">
                                    @foreach ($projects->get($group->id) as $project)
                                        <option value="{{ $project->id }}" @selected((string) old('project_id') === (string) $project->id)>{{ $project->name }}</option>
                                    @endforeach
                                </optgroup>
                            @endforeach
                        </x-input>
                        <x-input name="new_task_name" label="New task" maxlength="160" :value="old('new_task_name')" :error="$errors->first('new_task_name')" />
                        <x-input name="new_task_scope" label="Scope (optional)" maxlength="400" wrapper="flex-1" full :value="old('new_task_scope')" :error="$errors->first('new_task_scope')" />
                    </div>
                </fieldset>
            @endif

            <x-input name="note" label="Note (optional)" maxlength="255" full :value="old('note')" :error="$errors->first('note')" />

            <div class="flex flex-wrap items-end gap-3">
                @if ($forOthers)
                    <x-input type="select" name="worker_person_id" label="Who did the work" wrapper="min-w-0" class="min-w-0 max-w-full" :error="$errors->first('worker_person_id')">
                        <option value="">{{ $person !== null ? 'I did' : 'Pick a person' }}</option>
                        @foreach ($workers as $worker)
                            <option value="{{ $worker->id }}" @selected((string) old('worker_person_id') === (string) $worker->id)>{{ $worker->name() }}</option>
                        @endforeach
                    </x-input>
                @endif
                @if ($countsFor->isNotEmpty())
                    <x-input type="select" name="credit_person_id" label="These hours count for someone else" wrapper="min-w-0" class="min-w-0 max-w-full" :error="$errors->first('credit_person_id')">
                        <option value="">No, they count for {{ $forOthers ? 'the person who did the work' : 'me' }}</option>
                        @foreach ($countsFor as $other)
                            <option value="{{ $other->id }}" @selected((string) old('credit_person_id') === (string) $other->id)>{{ $other->name() }}</option>
                        @endforeach
                    </x-input>
                @endif
            </div>

            @if ($carryChoices !== [])
                <div>
                    <x-input type="select" name="count_in_period" label="Count these hours in" wrapper="min-w-0" class="min-w-0 max-w-full" :error="$errors->first('count_in_period')">
                        @foreach ($carryChoices as $choice)
                            @php($isThis = $choice->key() === $thisPeriod->key())
                            <option value="{{ $isThis ? '' : $choice->key() }}" @selected((string) old('count_in_period') === ($isThis ? '' : $choice->key()))>
                                {{ $isThis ? 'The period the work was done in' : $choice->label() }}
                            </option>
                        @endforeach
                    </x-input>
                    <p class="mt-1 max-w-xl text-sm text-bend-soft">Another period only moves where the hours count. The date stays as worked.</p>
                </div>
            @endif

            @if ($errors->has('doubles') && ! $errors->has('hours'))
                <label class="flex items-center gap-2 text-sm font-semibold"><input type="checkbox" name="not_a_double" value="1"> These are not doubles</label>
            @endif

            <div><x-button>Record the hours</x-button></div>
        </form>
    </x-card>

    <x-section-heading>Recent entries</x-section-heading>
    <p class="mb-2 text-sm text-bend-soft">Entries from {{ $earliest->format('j F Y') }} that you did, entered, or that count for you. A wrong entry is withdrawn with a reason and recorded again; it stays here, marked withdrawn.</p>
    @if ($entries->isEmpty())
        <p class="text-sm text-bend-soft">No entries yet.</p>
    @else
        <x-table>
            <thead>
                <tr><th>Date</th><th>Task</th><th>Hours</th><th>Who</th><th>Note</th><th>Withdraw</th></tr>
            </thead>
            <tbody>
                @foreach ($entries as $entry)
                    <tr @class(['text-bend-soft' => $entry->withdrawn_at !== null])>
                        <td class="whitespace-nowrap">{{ $entry->work_date->format('j M Y') }}</td>
                        <td @class(['line-through' => $entry->withdrawn_at !== null])>{{ $entry->task->project->group->label() }}: {{ $entry->task->project->name }}: {{ $entry->task->name }}</td>
                        <td @class(['tabular-nums', 'line-through' => $entry->withdrawn_at !== null])>{{ \Modules\WorkHours\Entries\RecordEntry::number($entry->hours) }}</td>
                        <td>
                            {{ $entry->worker->name() }}
                            @if ($entry->credit_person_id !== $entry->worker_person_id)
                                <span class="text-bend-soft">(counts for {{ $entry->creditTo->name() }})</span>
                            @endif
                        </td>
                        <td @class(['line-through' => $entry->withdrawn_at !== null])>{{ $entry->note }}</td>
                        <td>
                            @if ($entry->withdrawn_at !== null)
                                <x-badge>Withdrawn</x-badge> {{ $entry->withdrawal_reason }}
                            @elseif (Gate::allows('withdraw-entry', $entry))
                                <form method="POST" action="/work-hours/entries/{{ $entry->id }}/withdraw" class="flex gap-1">
                                    @csrf
                                    <input name="reason" required maxlength="255" placeholder="Why" aria-label="Why withdraw this entry" class="rounded-lg border border-bend-line bg-white px-2 py-1 text-sm">
                                    <x-button variant="secondary" size="sm">Withdraw</x-button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
    @endif
@endsection
