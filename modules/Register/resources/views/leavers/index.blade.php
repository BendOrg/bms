@extends('layouts.app')
@section('title', 'Leavers')
@section('content')
    <x-breadcrumb :trail="[['Residents', route('register.overview', [], false)]]" class="print:hidden">Leavers</x-breadcrumb>
    <x-page-heading>Leavers</x-page-heading>
    <x-print-header>The people BMS counted as having left Bend, from @date($from) to @date($to).</x-print-header>

    <x-help as="div" class="mb-3 max-w-3xl print:hidden">
        <p>The people BMS counted as having left Bend, newest first. This is only a record: there is nothing for you to do here.</p>
        <p class="mt-2">Every night BMS looks for people who no longer live here, own a lot or care for someone here. It waits some days, in case they are only moving house. Then two things happen:</p>
        <ol class="mt-1 list-decimal pl-5">
            <li>They are taken out of all their groups. They can still log in, but see only their own details and work hours.</li>
            <li>Some months later, their log-in is switched off.</li>
        </ol>
        <p class="mt-2">The BMS Application Policy says how many days and months.</p>
    </x-help>

    @foreach ($notes as $note)
        <x-flash warn>{{ $note }}</x-flash>
    @endforeach

    <x-card tone="amber" padding="sm" class="mb-4 print:hidden"><x-form-row as="form" method="GET" action="{{ route('register.leavers', [], false) }}" class="text-sm">
        {{-- :error="null": A filter: nothing in it is refused, and another form's errors are not its own (#215). --}}
        <x-field label="From" type="date" name="from" :value="$from->toDateString()" :error="null" :old="false" />
        <x-field label="To" type="date" name="to" :value="$to->toDateString()" :error="null" :old="false" />
        <x-button>Show</x-button>
        <x-print-button class="ml-auto" />
    </x-form-row></x-card>

    <x-table label="Leavers">
        <thead><tr><th>When</th><th>Person</th><th>What happened</th><th>Why</th><th>Community groups left</th><th>Access groups left</th></tr></thead>
        <tbody>
            @forelse ($events as $event)
                <tr data-leaver-event="1">
                    <td class="whitespace-nowrap">@datetime($event->happenedAt)</td>
                    <td>
                        @can('see-person', $event->contact)
                            <a href="{{ route('register.contacts.show', $event->contact->id, false) }}">{{ $event->contact->name }}</a>
                        @else
                            {{ $event->contact->name }}
                        @endcan
                    </td>
                    @if ($event->kind === 'switched_off')
                        <td>Log-in switched off</td>
                        <td>
                            @if ($event->months !== null && $event->leftOn !== null)
                                {{ $event->months }} {{ Str::plural('month', $event->months) }} after leaving Bend on @date($event->leftOn)
                            @else
                                <span class="text-muted">Not recorded</span>
                            @endif
                        </td>
                        <td></td>
                        <td></td>
                    @else
                        <td>Counted as having left</td>
                        <td>
                            @if ($event->neverConnected)
                                Never lived here, owned a lot or cared for someone here; counted as having left on @date($event->leftOn)
                            @elseif ($event->leftOn !== null)
                                Last day at Bend @date($event->leftOn)
                            @endif
                            @if ($event->graceDays !== null && ! $event->neverConnected)
                                <br>BMS waited {{ $event->graceDays }} {{ Str::plural('day', $event->graceDays) }}
                            @endif
                        </td>
                        <td>
                            @if ($event->groupsLeft === null)
                                <span class="text-muted">Not recorded</span>
                            @else
                                {{ $event->groupsLeft === [] ? 'None' : implode(', ', $event->groupsLeft) }}
                            @endif
                        </td>
                        <td>
                            @if ($event->accessGroupsLeft === null)
                                <span class="text-muted">Not recorded</span>
                            @else
                                {{ $event->accessGroupsLeft === [] ? 'None' : implode(', ', $event->accessGroupsLeft) }}
                            @endif
                        </td>
                    @endif
                </tr>
            @empty
                <x-empty colspan="6">Nobody was counted as having left, and no log-in was switched off, in this period.</x-empty>
            @endforelse
        </tbody>
    </x-table>
@endsection
