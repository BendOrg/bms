@extends('layouts.app')
@section('title', 'Possible doubles '.$period->label())
@section('content')
    @php
        $number = fn (float $value) => \Modules\WorkHours\Entries\RecordEntry::number($value);
        $back = '/work-hours/periods/'.$period->key().'/doubles';
    @endphp

    <x-page-heading>Possible doubles: {{ $period->label() }}</x-page-heading>
    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif
    @if ($errors->any())
        <x-flash warn>{{ $errors->first() }}</x-flash>
    @endif

    <p class="mb-4 flex flex-wrap items-center gap-3 text-sm print:hidden">
        <a href="/work-hours/periods/{{ $period->key() }}">&larr; Overview</a>
    </p>

    <p class="mb-4 max-w-3xl text-sm text-bend-soft">Look at these before billing. Each group is either one person's lines for the same task and day, or one person's day with more hours than allowed. Withdraw the wrong line, or keep all of them if they are right. A group leaves this list once it has one line, or all its lines are kept.</p>

    @if ($groups === [])
        <p class="text-sm text-bend-soft">Nothing is waiting to be looked at in this period.</p>
    @endif

    @foreach ($groups as $group)
        @php $first = $group['entries']->first(); @endphp
        <x-card tone="{{ $group['kind'] === 'day' ? 'orange' : 'amber' }}" class="mb-4 break-inside-avoid">
            <h2 class="mb-2 font-semibold">
                @if ($group['kind'] === 'same')
                    {{ $first->creditTo->name() }}: {{ $first->task->name }}, {{ $group['date']->format('j F Y') }}
                    <span class="block text-sm font-normal text-bend-soft">{{ $group['entries']->count() }} lines on the same task and day, {{ $number($group['total']) }} h in all.</span>
                @else
                    {{ $first->worker->name() }}: {{ $group['date']->format('j F Y') }}
                    <span class="block text-sm font-normal text-bend-soft">{{ $number($group['total']) }} h on one day, more than the {{ $maxHours }} h allowed.</span>
                @endif
            </h2>
            <x-table>
                <thead>
                    <tr><th>Task</th><th class="text-right">Hours</th><th>Who</th><th>From</th><th>Note</th><th>Looked at</th><th class="print:hidden">Withdraw</th></tr>
                </thead>
                <tbody>
                    @foreach ($group['entries'] as $entry)
                        <tr>
                            <td>{{ $entry->task->project->group->label() }}: {{ $entry->task->project->name }}: {{ $entry->task->name }}</td>
                            <td class="text-right tabular-nums">{{ $number($entry->hours) }}</td>
                            <td>
                                {{ $entry->worker->name() }}
                                @if ($entry->credit_person_id !== $entry->worker_person_id)
                                    <span class="text-bend-soft">(counts for {{ $entry->creditTo->name() }})</span>
                                @endif
                            </td>
                            <td>{{ \Modules\WorkHours\Entries\DoubleCheck::source($entry) }}</td>
                            <td>{{ $entry->note }}</td>
                            <td>
                                @if ($entry->double_kept_by !== null)
                                    Kept {{ $entry->double_kept_at->format('j M Y') }}
                                @elseif ($entry->double_confirmed_by !== null)
                                    <span class="text-bend-soft">Recorded as not a double</span>
                                @endif
                            </td>
                            <td class="print:hidden">
                                @can('withdraw-entry', $entry)
                                    <form method="POST" action="/work-hours/entries/{{ $entry->id }}/withdraw" class="flex gap-1">
                                        @csrf
                                        <input type="hidden" name="back" value="{{ $back }}">
                                        <input name="reason" required maxlength="255" placeholder="Why" aria-label="Why withdraw this line" class="rounded-lg border border-bend-line bg-white px-2 py-1 text-sm">
                                        <x-button variant="secondary" size="sm">Withdraw</x-button>
                                    </form>
                                @endcan
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
            @can('keep-doubles')
                <form method="POST" action="/work-hours/doubles/keep" class="mt-3 print:hidden">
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
