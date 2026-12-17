@extends('layouts.app')
@section('title', 'Leavers')
@section('content')
    <x-breadcrumb :trail="[['Residents', route('register.overview', [], false)]]" class="print:hidden">Leavers</x-breadcrumb>
    <x-page-heading>Leavers</x-page-heading>
    <x-print-header>What the leavers job did from @date($from) to @date($to).</x-print-header>

    <x-help class="mb-3 print:hidden">What the nightly leavers job did, newest first. Someone no longer living on, owning or caring for someone on a lot becomes a leaving user once the grace days after their last connected day have passed, and leaves their community groups and access groups. Their log-in is switched off the set number of months after that day. Nothing here needs doing; it is a record of what happened.</x-help>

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
                        <td>Became a leaving user</td>
                        <td>
                            @if ($event->neverConnected)
                                Never connected to Bend; counts as leaving on @date($event->leftOn)
                            @elseif ($event->leftOn !== null)
                                Last connected @date($event->leftOn)
                            @endif
                            @if ($event->graceDays !== null && ! $event->neverConnected)
                                <br>{{ $event->graceDays }} grace {{ Str::plural('day', $event->graceDays) }}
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
                <x-empty colspan="6">The leavers job changed nothing in this period.</x-empty>
            @endforelse
        </tbody>
    </x-table>
@endsection
