@extends('layouts.app')
@section('title', 'Possible doubles '.$period->label())
@section('content')
    @php
        $back = route('wh.periods.doubles', $period->key(), false);
    @endphp

    <div class="flex flex-wrap items-center justify-between gap-x-6">
        <x-page-heading :sub="$period->label()">Possible doubles</x-page-heading>
        <div class="print:hidden"><x-workhours::period-picker :periods="$periods" :period="$period" to="doubles" /></div>
    </div>

    <div class="mb-4 flex flex-wrap items-center gap-2 print:hidden">
        <x-back-link href="{{ route('wh.periods.show', $period->key(), false) }}">Overview</x-back-link>
    </div>

    <x-help class="mb-4 max-w-3xl">Look at these before billing. Each group is either one person's lines for the same task and day, or one person's day with more hours than allowed. Withdraw the wrong line, or keep all of them if they are right. A group leaves this list once it has one line, or all its lines are kept.</x-help>

    @if ($groups === [])
        <x-empty>Nothing is waiting to be looked at in this period.</x-empty>
    @endif

    @foreach ($groups as $group)
        @php $first = $group['entries']->first(); @endphp
        <x-card tone="{{ $group['kind'] === 'day' ? 'orange' : 'amber' }}" class="mb-4 break-inside-avoid">
            <x-heading size="base" colour="body" class="mb-2" id="double-{{ $loop->index }}-heading">
                @if ($group['kind'] === 'same')
                    {{ $first->creditTo->name }}: {{ $first->task->name }}, @dateLong($group['date'])
                    <span class="block text-sm font-normal text-muted">{{ $group['entries']->count() }} lines on the same task and day, @hours($group['total']) h in all.</span>
                @else
                    {{ $first->worker->name }}: @dateLong($group['date'])
                    <span class="block text-sm font-normal text-muted">@hours($group['total']) h on one day, more than the {{ $maxHours }} h allowed.</span>
                @endif
            </x-heading>
            <x-table labelledby="double-{{ $loop->index }}-heading">
                <thead>
                    <tr><th>Task</th><th class="text-right">Hours</th><th>Who</th><th>From</th><th>Note</th><th>Looked at</th><th class="print:hidden">Withdraw</th></tr>
                </thead>
                <tbody>
                    @foreach ($group['entries'] as $entry)
                        <tr>
                            <td>{{ $entry->task->project->group->label() }}: {{ $entry->task->project->name }}: {{ $entry->task->name }}</td>
                            <td class="text-right tabular-nums">@hours($entry->hours)</td>
                            <td>
                                {{ $entry->worker->name }}
                                @if ($entry->credit_contact_id !== $entry->worker_contact_id)
                                    <span class="text-muted">(counts for {{ $entry->creditTo->name }})</span>
                                @endif
                            </td>
                            <td>{{ $entry->source() }}</td>
                            <td>{{ $entry->noteBesideTask() }}</td>
                            <td>
                                @if ($entry->double_kept_by !== null)
                                    Kept @date($entry->double_kept_at)
                                @elseif ($entry->double_confirmed_by !== null)
                                    <span class="text-muted">Recorded as not a double</span>
                                @endif
                            </td>
                            <td class="print:hidden">
                                @can('withdraw-entry', $entry)
                                    <x-dialog id="withdraw-entry-{{ $entry->id }}" title="Withdraw the entry of {{ $entry->worker->name }}" trigger="Withdraw" button>
                                        <form method="POST" action="{{ route('wh.entries.withdraw', $entry->id, false) }}" class="flex flex-col gap-3">
                                            @csrf
                                            <input type="hidden" name="back" value="{{ $back }}">
                                            <input type="hidden" name="dialog" value="withdraw-entry-{{ $entry->id }}">
                                            <x-field name="reason" personal-note required maxlength="255" label="Why" full :returned="old('dialog') === 'withdraw-entry-'.$entry->id" />
                                            <x-form-actions>
                                                <x-button size="sm">Withdraw</x-button>
                                                <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                                            </x-form-actions>
                                        </form>
                                    </x-dialog>
                                @endcan
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
            @can('keep-doubles')
                <form method="POST" action="{{ route('wh.doubles.keep', [], false) }}" class="mt-3 print:hidden">
                    @csrf
                    @foreach ($group['entries'] as $entry)
                        <input type="hidden" name="entry_ids[]" value="{{ $entry->id }}">
                    @endforeach
                    <x-button variant="secondary" size="sm">Keep all</x-button>
                </form>
            @endcan
        </x-card>
    @endforeach
@endsection
