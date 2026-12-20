@extends('layouts.app')
@section('title', 'Paper sheet '.$sheet->ref)
@section('flash-except', 'doubles')
@section('content')
    <x-page-heading>Paper sheet {{ $sheet->ref }}</x-page-heading>
    <div class="mb-4 print:hidden"><x-back-link href="{{ route('wh.paper.index', [], false) }}">All paper sheets</x-back-link></div>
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
                <p class="mt-1">If these are not doubles, tick "These are not doubles" below and enter the line again.</p>
            @endif
        </x-flash>
    @endif

    <x-card class="max-w-3xl">
        <dl class="grid grid-cols-label gap-x-4 gap-y-1 text-sm">
            <dt class="font-semibold">Whose sheet</dt><dd>{{ $sheet->contact?->name }}</dd>
            <dt class="font-semibold">Handed in</dt><dd>@dateLong($received), logged by {{ $names[$sheet->received_by] ?? 'someone' }}</dd>
            <dt class="font-semibold">Total on the sheet</dt><dd class="tabular-nums">@hours((float) $sheet->hours_on_sheet) hours</dd>
            <dt class="font-semibold">Entered so far</dt><dd class="tabular-nums">@hours($enteredTotal) hours</dd>
            @if ($sheet->scan_path !== null)
                <dt class="font-semibold">Scan</dt><dd><a href="{{ route('wh.files.show', ['kind' => 'paper-sheet', 'id' => $sheet->id], false) }}" target="_blank" rel="noopener">Open the scan</a></dd>
            @endif
            <dt class="font-semibold">Status</dt>
            <dd>
                @if ($sheet->withdrawn_at !== null)
                    <x-badge>Withdrawn</x-badge> {{ $sheet->withdrawal_reason }}
                @elseif ($sheet->status === 'entered')
                    Checked by {{ $names[$sheet->checked_by] ?? 'someone' }} on @dateLong($sheet->checked_at).
                    @if ($sheet->difference_reason !== null)
                        <span class="block">The lines differ from the total on the sheet: {{ $sheet->difference_reason }}</span>
                    @endif
                @else
                    To enter
                @endif
            </dd>
        </dl>
        @if ($mayWithdraw)
            <div class="mt-3 flex flex-wrap gap-2 border-t border-divider pt-3 print:hidden">
                <x-dialog id="withdraw-sheet" title="Withdraw the sheet" trigger="Withdraw the sheet" button>
                    <form method="POST" action="{{ route('wh.paper.withdraw', $sheet->id, false) }}" class="flex flex-col gap-3">
                        @csrf
                        <input type="hidden" name="dialog" value="withdraw-sheet">
                        <x-field name="reason" personal-note label="Logged by mistake? Withdraw the sheet, saying why" required maxlength="255" full :old="false" :returned="old('dialog') === 'withdraw-sheet'" />
                        <x-form-actions>
                            <x-button variant="danger" size="sm">Withdraw the sheet</x-button>
                            <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                        </x-form-actions>
                    </form>
                </x-dialog>
            </div>
        @endif
    </x-card>

    <x-section-heading id="lines-heading">Lines on this sheet</x-section-heading>
    {{-- Entering a line is a button at the top of the lines, its form in a pop-up (#393). A refused line, or one
         that may be a double, opens the pop-up again with what was typed. --}}
    @if ($sheet->status === 'to_enter' && $sheet->withdrawn_at === null)
        <div class="mb-3">
            <x-dialog id="enter-line" title="Enter a line from sheet {{ $sheet->ref }}" trigger="Enter a line" button>
                <x-help class="mb-2">One line per day and task, as written on the sheet. Dates from @dateLong($earliest) to @dateLong($received) (the day it was handed in) can be entered, and at most {{ $maxHours }} hours for one day. The list shows the tasks of {{ $sheet->contact->name }}’s own groups; the task codes on the printed sheet are shown before each task.</x-help>
                @if ($groups->isEmpty())
                    <x-help class="mb-2">{{ $sheet->contact->name }} is not a member of any group, so there is no task to enter. Add them to the group they worked for first.</x-help>
                @endif
                <form method="POST" action="{{ route('wh.paper.lines.store', $sheet->id, false) }}" data-submit-once class="flex flex-col gap-4">
                    @csrf
                    <input type="hidden" name="dialog" value="enter-line">
                    <x-form-row>
                        <x-field type="date" name="work_date" label="Date" required min="{{ $earliest->toDateString() }}" max="{{ $received->toDateString() }}" :returned="old('dialog') === 'enter-line'" />
                        <x-field type="number" name="hours" label="Hours" required min="0.01" max="{{ $maxHours }}" step="0.01" :returned="old('dialog') === 'enter-line'" />
                        <x-field type="select" name="task_id" label="Task" required wrapper="min-w-0 flex-1" full class="min-w-0 max-w-full" :returned="old('dialog') === 'enter-line'">
                            <option value="">Pick a task</option>
                            @foreach ($groups->reject(fn ($shown) => $shown->isCommittee()) as $group)
                                @if ($projects->get($group->id, collect())->contains(fn ($project) => $project->tasks->isNotEmpty()))
                                    <optgroup label="{{ $group->label() }}">
                                        @foreach ($projects->get($group->id, collect()) as $project)
                                            @foreach ($project->tasks as $task)
                                                <option value="{{ $task->id }}" @selected(old('dialog') === 'enter-line' && (string) old('task_id') === (string) $task->id)>T{{ $task->id }} {{ $group->label() }} › {{ $project->name }} › {{ $task->name }}</option>
                                            @endforeach
                                        @endforeach
                                    </optgroup>
                                @endif
                            @endforeach
                            <option value="new" @selected(old('dialog') === 'enter-line' && old('task_id') === 'new')>Something not on the list</option>
                        </x-field>
                    </x-form-row>

                    <x-fieldset legend="Something not on the list" :stack="false">
                        <x-help class="mb-2">Only when you picked "Something not on the list": choose the group's project and name the task. It is listed at once and the group's convenors are told.</x-help>
                        <x-form-row>
                            <x-field type="select" name="project_id" label="Project" needed="for a new task" wrapper="min-w-0" class="min-w-0 max-w-full" :returned="old('dialog') === 'enter-line'">
                                <option value="">Pick a project</option>
                                @foreach ($groups->reject(fn ($shown) => $shown->isCommittee()) as $group)
                                    <optgroup label="{{ $group->label() }}">
                                        @foreach ($projects->get($group->id, collect()) as $project)
                                            <option value="{{ $project->id }}" @selected(old('dialog') === 'enter-line' && (string) old('project_id') === (string) $project->id)>{{ $project->name }}</option>
                                        @endforeach
                                    </optgroup>
                                @endforeach
                            </x-field>
                            <x-field name="new_task_name" label="New task" needed="for a new task" maxlength="160" :returned="old('dialog') === 'enter-line'" />
                            <x-field name="new_task_scope" label="Scope (optional)" maxlength="400" wrapper="flex-1" full :returned="old('dialog') === 'enter-line'" />
                        </x-form-row>
                    </x-fieldset>

                        <x-field name="note" personal-note label="Note (optional)" maxlength="255" wrapper="flex-1" full :returned="old('dialog') === 'enter-line'" />
                        <x-field type="select" name="credit_contact_id" label="These hours count for someone else" wrapper="min-w-0" class="min-w-0 max-w-full" :returned="old('dialog') === 'enter-line'">
                            <option value="">No, they count for {{ $sheet->contact?->name }}</option>
                            @foreach ($people as $other)
                                @continue($other->id === $sheet->contact_id)
                                <option value="{{ $other->id }}" @selected(old('dialog') === 'enter-line' && (string) old('credit_contact_id') === (string) $other->id)>{{ $other->name }}</option>
                            @endforeach
                        </x-field>

                    @if ($errors->has('doubles') && ! $errors->has('hours'))
                        <x-checkbox name="not_a_double" value="1" class="text-sm font-semibold">These are not doubles</x-checkbox>
                    @endif

                    <x-form-actions>
                        <x-button size="sm">Enter the line</x-button>
                        <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                    </x-form-actions>
                </form>
            </x-dialog>
        </div>
    @endif
    @if ($entries->isEmpty())
        <x-empty>No lines entered yet.</x-empty>
    @else
        <x-table labelledby="lines-heading">
            <thead>
                <tr><th>Date</th><th>Task</th><th>Hours</th><th>Note</th><th>Withdraw</th></tr>
            </thead>
            <tbody>
                @foreach ($entries as $entry)
                    <tr @class(['text-muted' => $entry->withdrawn_at !== null])>
                        <td class="whitespace-nowrap">@date($entry->work_date)</td>
                        <x-struck :when="$entry->withdrawn_at !== null">
                            {{ $entry->task->project->group->label() }}: {{ $entry->task->project->name }}: {{ $entry->task->name }}
                            @if ($entry->credit_contact_id !== $entry->worker_contact_id)
                                <span class="text-muted">(counts for {{ $entry->creditTo->name }})</span>
                            @endif
                        </x-struck>
                        <x-struck :when="$entry->withdrawn_at !== null" class="tabular-nums">@hours($entry->hours)</x-struck>
                        <x-struck :when="$entry->withdrawn_at !== null">{{ $entry->note }}</x-struck>
                        <td>
                            @if ($entry->withdrawn_at !== null)
                                <x-badge>Withdrawn</x-badge> {{ $entry->withdrawal_reason }}
                            @elsecan('withdraw-entry', $entry)
                                <x-dialog id="withdraw-entry-{{ $entry->id }}" title="Withdraw the entry of {{ $entry->worker->name }}" trigger="Withdraw" button>
                                    <form method="POST" action="{{ route('wh.entries.withdraw', $entry->id, false) }}" class="flex flex-col gap-3">
                                        @csrf
                                        <input type="hidden" name="back" value="{{ route('wh.paper.show', $sheet->id, false) }}">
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

    @if ($sheet->status === 'to_enter' && $sheet->withdrawn_at === null)
        <x-section-heading>Check the sheet</x-section-heading>
        <x-card tone="amber" class="max-w-3xl">
            <p class="mb-2 text-sm">
                The lines add up to <b>@hours($enteredTotal)</b> hours; the sheet says <b>@hours((float) $sheet->hours_on_sheet)</b>.
                @if ($totalsDiffer)
                    They differ, so say why before marking the sheet entered.
                @else
                    They match.
                @endif
            </p>
            <x-dialog id="mark-entered" title="Mark the sheet entered" trigger="Mark the sheet entered" button>
                <form method="POST" action="{{ route('wh.paper.check', $sheet->id, false) }}" class="flex flex-col gap-3">
                    @csrf
                    <input type="hidden" name="dialog" value="mark-entered">
                    @if ($totalsDiffer)
                        <x-field name="difference_reason" personal-note label="Why the total differs" required maxlength="255" full :returned="old('dialog') === 'mark-entered'" />
                    @else
                        <p class="text-sm">The lines match the total on the sheet.</p>
                    @endif
                    <x-form-actions>
                        <x-button size="sm">Mark the sheet entered</x-button>
                        <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                    </x-form-actions>
                </form>
            </x-dialog>
        </x-card>
    @endif
@endsection
