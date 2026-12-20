@extends('layouts.app')
@section('title', 'Entries on '.$task->name.' '.$period->label())
@section('content')
    <x-page-heading>Entries on {{ $task->name }}: {{ $period->label() }}</x-page-heading>

    <p class="mb-4 flex flex-wrap items-center gap-3 text-sm print:hidden">
        <x-back-link href="{{ route('wh.periods.tasks', $period->key(), false) }}">Tasks this period</x-back-link>
        <x-back-link href="{{ route('wh.periods.unapproved', $period->key(), false) }}">Hours on unapproved tasks</x-back-link>
    </p>
    <x-help class="mb-4 max-w-3xl">{{ $task->project->group->label() }}: {{ $task->project->name }}. The entries that count in this period, and the withdrawn ones struck through. This page is for staff only; the GM reports name nobody.</x-help>

    @if ($entries->isEmpty())
        <x-empty>No hours on this task count in this period.</x-empty>
    @else
        <x-table label="Entries on this task">
            <thead>
                <tr><th>Date</th><th>Who did the work</th><th>Counts for</th><th class="text-right">Hours</th><th>Source</th><th>Withdrawn</th>@if ($mayMove)<th></th>@endif</tr>
            </thead>
            <tbody>
                @foreach ($entries as $entry)
                    @php($struck = $entry->withdrawn_at !== null)
                    <tr @class(['text-muted' => $struck])>
                        <x-struck :when="$struck" class="whitespace-nowrap">@date($entry->work_date)</x-struck>
                        <x-struck :when="$struck">{{ $entry->worker->name }}</x-struck>
                        <x-struck :when="$struck">{{ $entry->creditTo->name }}</x-struck>
                        <x-struck :when="$struck" class="text-right tabular-nums">@hours($entry->hours)</x-struck>
                        <x-struck :when="$struck">{{ $entry->source() }}</x-struck>
                        <td>
                            @if ($struck)
                                <x-badge>Withdrawn</x-badge> {{ $entry->withdrawal_reason }}
                            @endif
                        </td>
                        @if ($mayMove)
                            <td>
                                @unless ($struck)
                                    <x-dialog id="move-entry-{{ $entry->id }}" title="Move the entry of {{ $entry->worker->name }} to another task" trigger="Move" button>
                                        <form method="POST" action="{{ route('wh.entries.move', $entry->id, false) }}" class="flex flex-col gap-3">
                                            @csrf
                                            <input type="hidden" name="dialog" value="move-entry-{{ $entry->id }}">
                                            <x-field type="select" name="task_id" label="Move to" required full :returned="old('dialog') === 'move-entry-'.$entry->id">
                                                <option value="">Pick a task</option>
                                                @foreach ($targets as $target)
                                                    <optgroup label="{{ $target['label'] }}">
                                                        @foreach ($target['tasks'] as $option)
                                                            @if ($option['id'] !== $entry->task_id)
                                                                <option value="{{ $option['id'] }}">{{ $option['text'] }}</option>
                                                            @endif
                                                        @endforeach
                                                    </optgroup>
                                                @endforeach
                                            </x-field>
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
