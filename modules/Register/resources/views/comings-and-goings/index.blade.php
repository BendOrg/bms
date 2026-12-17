@extends('layouts.app')
@section('title', 'Comings and goings')
@section('content')
    <x-breadcrumb :trail="[['Residents', route('register.overview', [], false)]]" class="print:hidden">Comings and goings</x-breadcrumb>
    <x-page-heading>Comings and goings</x-page-heading>
    <x-print-header>Recorded from @date($from) to @date($to).</x-print-header>

    <x-help class="mb-3 print:hidden">Every move-in and move-out on every lot, whoever recorded it, listed by when it was recorded. A move entered late with an earlier date shows on the day it was entered.</x-help>

    @foreach ($notes as $note)
        <x-flash warn>{{ $note }}</x-flash>
    @endforeach

    <x-card tone="amber" padding="sm" class="mb-4 print:hidden"><form method="GET" action="{{ route('register.comings-and-goings', [], false) }}" class="flex flex-wrap items-end gap-3 text-sm">
        {{-- :error="null": A filter: nothing in it is refused, and another form's errors are not its own (#215). --}}
        <x-field label="Recorded from" type="date" name="from" :value="$from->toDateString()" :error="null" :old="false" />
        <x-field label="To" type="date" name="to" :value="$to->toDateString()" :error="null" :old="false" />
        <x-button>Show</x-button>
        <x-print-button class="ml-auto" />
    </form></x-card>

    <x-table label="Comings and goings">
        <thead><tr><th>Recorded</th><th>Lot</th><th>Household</th><th>Person</th><th>Role</th><th>Move</th><th>By</th></tr></thead>
        <tbody>
            @forelse ($movements as $movement)
                @php($stay = $movement->stay)
                <tr data-movement @class(['line-through text-bend-soft' => $stay->withdrawn_at !== null])>
                    <td class="whitespace-nowrap">@datetime($movement->recordedAt)</td>
                    <td>Lot {{ $stay->household->lot->lot_no }}</td>
                    <td>{{ $stay->household->label }}</td>
                    <td>
                        @can('see-person', $stay->contact)
                            <a href="{{ route('register.contacts.show', $stay->contact_id, false) }}">{{ $stay->contact->name }}</a>
                        @else
                            {{ $stay->contact->name }}
                        @endcan
                    </td>
                    <td>{{ $stay->roleLabel() }}</td>
                    <td class="whitespace-nowrap">
                        {{ $movement->direction === 'in' ? 'Moved in' : 'Moved out' }} @date($movement->date)
                        {{-- inline-block keeps the row's strike-through off the reason. --}}
                        @if ($stay->withdrawn_at !== null)<br><span class="inline-block whitespace-normal">Withdrawn: {{ $stay->withdrawal_reason }}</span>@endif
                    </td>
                    <td>{{ $movement->by }}@if ($movement->as !== 'system') <span class="text-bend-soft">as {{ $movement->as }}</span>@endif</td>
                </tr>
            @empty
                <x-empty colspan="7">No move was recorded in this period.</x-empty>
            @endforelse
        </tbody>
    </x-table>
@endsection
