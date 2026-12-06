@extends('layouts.app')
@section('title', 'Paper sheet '.$sheet->ref)
@section('content')
    @php($number = fn (float $value) => \Modules\WorkHours\Entries\RecordEntry::number($value))
    <x-page-heading>Paper sheet {{ $sheet->ref }}</x-page-heading>
    <p class="mb-4 text-sm"><a href="/work-hours/paper">&larr; All paper sheets</a></p>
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
                <p class="mt-1">If these are not doubles, tick "These are not doubles" below and enter the line again.</p>
            @endif
        </div>
    @elseif ($errors->any())
        <x-flash warn>{{ $errors->first() }}</x-flash>
    @endif

    <x-card class="max-w-3xl">
        <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-sm">
            <dt class="font-semibold">Whose sheet</dt><dd>{{ $sheet->contact?->name }}</dd>
            <dt class="font-semibold">Handed in</dt><dd>{{ $received->format('j F Y') }}, logged by {{ $names[$sheet->received_by] ?? 'someone' }}</dd>
            <dt class="font-semibold">Total on the sheet</dt><dd class="tabular-nums">{{ $number((float) $sheet->hours_on_sheet) }} hours</dd>
            <dt class="font-semibold">Entered so far</dt><dd class="tabular-nums">{{ $number($enteredTotal) }} hours</dd>
            @if ($sheet->scan_path !== null)
                <dt class="font-semibold">Scan</dt><dd><a href="/work-hours/files/paper-sheet/{{ $sheet->id }}" target="_blank" rel="noopener">Open the scan</a></dd>
            @endif
            <dt class="font-semibold">Status</dt>
            <dd>
                @if ($sheet->withdrawn_at !== null)
                    <x-badge>Withdrawn</x-badge> {{ $sheet->withdrawal_reason }}
                @elseif ($sheet->status === 'entered')
                    Checked by {{ $names[$sheet->checked_by] ?? 'someone' }} on {{ $sheet->checked_at->format('j F Y') }}.
                    @if ($sheet->difference_reason !== null)
                        <span class="block">The lines differ from the total on the sheet: {{ $sheet->difference_reason }}</span>
                    @endif
                @else
                    To enter
                @endif
            </dd>
        </dl>
        @if ($mayWithdraw)
            <form method="POST" action="/work-hours/paper/{{ $sheet->id }}/withdraw" class="mt-3 flex flex-wrap items-end gap-2 border-t border-bend-line pt-3">
                @csrf
                <x-input name="reason" label="Logged by mistake? Withdraw the sheet, saying why" required maxlength="255" wrapper="min-w-0 flex-1" full :error="$errors->first('reason')" />
                <x-button variant="secondary" size="sm">Withdraw the sheet</x-button>
            </form>
        @endif
    </x-card>

    @if ($sheet->status === 'to_enter' && $sheet->withdrawn_at === null)
        <x-section-heading>Enter a line</x-section-heading>
        <p class="mb-2 max-w-3xl text-sm text-bend-soft">One line per day and task, as written on the sheet. Dates from {{ $earliest->format('j F Y') }} to {{ $received->format('j F Y') }} (the day it was handed in) can be entered, and at most {{ $maxHours }} hours for one day. The task codes on the printed sheet are shown before each task.</p>
        <x-card tone="leaf">
            <form method="POST" action="/work-hours/paper/{{ $sheet->id }}/lines" class="flex flex-col gap-4">
                @csrf
                <div class="flex flex-wrap items-end gap-3">
                    <x-input type="date" name="work_date" label="Date" required min="{{ $earliest->toDateString() }}" max="{{ $received->toDateString() }}" :value="old('work_date')" :error="$errors->first('work_date')" />
                    <x-input type="number" name="hours" label="Hours" required min="0.01" max="{{ $maxHours }}" step="0.01" :value="old('hours')" :error="$errors->first('hours')" />
                    <x-input type="select" name="task_id" label="Task" required wrapper="min-w-0 flex-1" full class="min-w-0 max-w-full" :error="$errors->first('task_id')">
                        <option value="">Pick a task</option>
                        @foreach ($groups as $group)
                            @foreach ($projects->get($group->id) as $project)
                                @if ($project->tasks->isNotEmpty())
                                    <optgroup label="{{ $group->label() }}: {{ $project->name }}">
                                        @foreach ($project->tasks as $task)
                                            <option value="{{ $task->id }}" @selected((string) old('task_id') === (string) $task->id)>T{{ $task->id }} {{ $task->name }}</option>
                                        @endforeach
                                    </optgroup>
                                @endif
                            @endforeach
                        @endforeach
                        <option value="new" @selected(old('task_id') === 'new')>Something not on the list</option>
                    </x-input>
                </div>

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

                <div class="flex flex-wrap items-end gap-3">
                    <x-input name="note" label="Note (optional)" maxlength="255" wrapper="flex-1" full :value="old('note')" :error="$errors->first('note')" />
                    <x-input type="select" name="credit_contact_id" label="These hours count for someone else" wrapper="min-w-0" class="min-w-0 max-w-full" :error="$errors->first('credit_contact_id')">
                        <option value="">No, they count for {{ $sheet->contact?->name }}</option>
                        @foreach ($people as $other)
                            @continue($other->id === $sheet->contact_id)
                            <option value="{{ $other->id }}" @selected((string) old('credit_contact_id') === (string) $other->id)>{{ $other->name }}</option>
                        @endforeach
                    </x-input>
                </div>

                @if ($errors->has('doubles') && ! $errors->has('hours'))
                    <label class="flex items-center gap-2 text-sm font-semibold"><input type="checkbox" name="not_a_double" value="1"> These are not doubles</label>
                @endif

                <div><x-button>Enter the line</x-button></div>
            </form>
        </x-card>
    @endif

    <x-section-heading>Lines on this sheet</x-section-heading>
    @if ($entries->isEmpty())
        <p class="text-sm text-bend-soft">No lines entered yet.</p>
    @else
        <x-table>
            <thead>
                <tr><th>Date</th><th>Task</th><th>Hours</th><th>Note</th><th>Withdraw</th></tr>
            </thead>
            <tbody>
                @foreach ($entries as $entry)
                    <tr @class(['text-bend-soft' => $entry->withdrawn_at !== null])>
                        <td class="whitespace-nowrap">{{ $entry->work_date->format('j M Y') }}</td>
                        <td @class(['line-through' => $entry->withdrawn_at !== null])>
                            {{ $entry->task->project->group->label() }}: {{ $entry->task->project->name }}: {{ $entry->task->name }}
                            @if ($entry->credit_contact_id !== $entry->worker_contact_id)
                                <span class="text-bend-soft">(counts for {{ $entry->creditTo->name }})</span>
                            @endif
                        </td>
                        <td @class(['tabular-nums', 'line-through' => $entry->withdrawn_at !== null])>{{ $number($entry->hours) }}</td>
                        <td @class(['line-through' => $entry->withdrawn_at !== null])>{{ $entry->note }}</td>
                        <td>
                            @if ($entry->withdrawn_at !== null)
                                <x-badge>Withdrawn</x-badge> {{ $entry->withdrawal_reason }}
                            @elseif (Gate::allows('withdraw-entry', $entry))
                                <form method="POST" action="/work-hours/entries/{{ $entry->id }}/withdraw" class="flex gap-1">
                                    @csrf
                                    <input type="hidden" name="back" value="/work-hours/paper/{{ $sheet->id }}">
                                    <input name="reason" required maxlength="255" placeholder="Why" aria-label="Why withdraw this line" class="rounded-lg border border-bend-line bg-white px-2 py-1 text-sm">
                                    <x-button variant="secondary" size="sm">Withdraw</x-button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
    @endif

    @if ($sheet->status === 'to_enter' && $sheet->withdrawn_at === null)
        <x-section-heading>Check the sheet</x-section-heading>
        <x-card tone="amber" class="max-w-3xl">
            @php($differs = round($enteredTotal, 2) !== round((float) $sheet->hours_on_sheet, 2))
            <p class="mb-2 text-sm">
                The lines add up to <b>{{ $number($enteredTotal) }}</b> hours; the sheet says <b>{{ $number((float) $sheet->hours_on_sheet) }}</b>.
                @if ($differs)
                    They differ, so say why before marking the sheet entered.
                @else
                    They match.
                @endif
            </p>
            <form method="POST" action="/work-hours/paper/{{ $sheet->id }}/check" class="flex flex-wrap items-end gap-3">
                @csrf
                @if ($differs)
                    <x-input name="difference_reason" label="Why the total differs" required maxlength="255" wrapper="flex-1" full :value="old('difference_reason')" :error="$errors->first('difference_reason')" />
                @endif
                <x-button>Mark the sheet entered</x-button>
            </form>
        </x-card>
    @endif
@endsection
