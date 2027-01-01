@extends('layouts.app')
@section('title', $task->path().' '.$period->label())
@section('content')
    <div class="flex flex-wrap items-center justify-between gap-x-6">
        <x-page-heading :sub="$period->label()">{{ $task->path() }}</x-page-heading>
        <div class="print:hidden"><x-workhours::period-picker :periods="$periods" :period="$period" to="task" :task="$task->id" /></div>
    </div>

    <div class="mb-4 flex flex-wrap items-center gap-2 print:hidden">
        <x-back-link href="{{ route('wh.periods.tasks', $period->key(), false) }}#group-{{ $headId }}">Tasks this period</x-back-link>
        @can('view-wh-reports')
            <x-back-link href="{{ route('wh.periods.unapproved', $period->key(), false) }}">Hours on unapproved tasks</x-back-link>
        @endcan
    </div>
    <x-help class="mb-4 max-w-3xl">The entries on this task that count in this period, and the withdrawn ones struck through. This page is for staff only; the GM reports name nobody.</x-help>

    @if ($isBilled)
        <x-help class="mb-4 max-w-3xl">This period is billed. Withdraw its billing mark to move entries.</x-help>
    @endif

    @if ($entries->isEmpty())
        <x-empty>No hours on this task count in this period.</x-empty>
    @else
        <x-table label="Entries on this task">
            <thead>
                <tr><th>Date</th><th>Who did the work</th><th>Counts for</th><th class="text-right">Hours</th><th>Note</th><th>Source</th><th>Withdrawn</th>@if ($mayMove)<th></th>@endif</tr>
            </thead>
            <tbody>
                @foreach ($entries as $entry)
                    @php($struck = $entry->withdrawn_at !== null)
                    <tr @class(['text-muted' => $struck])>
                        <x-struck :when="$struck" class="whitespace-nowrap">@date($entry->work_date)</x-struck>
                        <x-struck :when="$struck">{{ $entry->worker->name }}</x-struck>
                        <x-struck :when="$struck">{{ $entry->creditTo->name }}</x-struck>
                        <x-struck :when="$struck" class="text-right tabular-nums">@hours($entry->hours)</x-struck>
                        <x-struck :when="$struck" class="min-w-48">{{ $entry->noteBesideTask() }}</x-struck>
                        <x-struck :when="$struck">{{ $entry->source() }}</x-struck>
                        <td>
                            @if ($struck)
                                <x-badge>Withdrawn</x-badge> {{ $entry->withdrawal_reason }}
                            @endif
                        </td>
                        @if ($mayMove)
                            <td>
                                @unless ($struck)
                                    <x-dialog id="move-entry-{{ $entry->id }}" :title="$entry->moveTitle()" trigger="Move" button>
                                        <form method="POST" action="{{ route('wh.entries.move', $entry->id, false) }}" class="flex flex-col gap-3">
                                            @csrf
                                            <input type="hidden" name="dialog" value="move-entry-{{ $entry->id }}">
                                            @if (filled($entry->note))
                                                <x-help>Note: {{ $entry->note }}</x-help>
                                            @endif
                                            @if (old('dialog') === 'move-entry-'.$entry->id && $errors->has('task_id'))
                                                <p role="alert" class="text-sm font-semibold text-danger">{{ $errors->first('task_id') }}</p>
                                            @endif
                                            {{-- The task list is loaded when the Move button is pressed (or at once when this pop-up reopens): one list per click, not one per row. --}}
                                            <div hx-get="{{ route('wh.entries.move-form', ['entry' => $entry->id] + (old('dialog') === 'move-entry-'.$entry->id && is_numeric(old('task_id')) ? ['task_id' => (int) old('task_id')] : []), false) }}" hx-swap="innerHTML"
                                                hx-trigger="{{ old('dialog') === 'move-entry-'.$entry->id ? 'load' : "click from:[data-dialog-open='move-entry-".$entry->id."'] once" }}" aria-live="polite">
                                                <x-help>Loading the tasks&hellip;</x-help>
                                            </div>
                                            <x-form-actions>
                                                <x-button size="sm">Move</x-button>
                                                <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                                            </x-form-actions>
                                        </form>
                                    </x-dialog>
                                @endunless
                            </td>
                        @endif
                    </tr>
                @endforeach
            </tbody>
        </x-table>
    @endif
@endsection
