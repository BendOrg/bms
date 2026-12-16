@extends('layouts.app')
@section('title', 'Comings and goings')
@section('content')
    <p class="text-sm text-bend-soft print:hidden"><a href="{{ route('register.overview', [], false) }}">Residents</a> › Comings and goings</p>
    <x-page-heading>Comings and goings</x-page-heading>
    <div class="mb-3 hidden print:block"><p class="text-sm">Comings and goings, @date($from) to @date($to), printed {{ $printedOn }}</p></div>

    <p class="mb-3 text-sm text-bend-soft print:hidden">Every move-in and move-out on every lot, whoever recorded it, listed by when it was recorded. A move entered late with an earlier date shows on the day it was entered.</p>

    @foreach ($notes as $note)
        <x-flash warn>{{ $note }}</x-flash>
    @endforeach

    <x-card tone="amber" padding="sm" class="mb-4 print:hidden"><form method="GET" action="{{ route('register.comings-and-goings', [], false) }}" class="flex flex-wrap items-end gap-3 text-sm">
        <x-field label="Recorded from" type="date" name="from" :value="$from->toDateString()" :error="null" :old="false" />
        <x-field label="To" type="date" name="to" :value="$to->toDateString()" :error="null" :old="false" />
        <x-button>Show</x-button>
        <button type="button" data-print class="ml-auto cursor-pointer rounded-lg border border-bend-teal px-2.5 py-1 text-bend-teal-dark hover:bg-white">Print</button>
    </form></x-card>

    <x-table>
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
                    <td>{{ \Modules\Register\Models\Occupancy::ROLES[$stay->role] ?? $stay->role }}</td>
                    <td class="whitespace-nowrap">
                        {{ $movement->direction === 'in' ? 'Moved in' : 'Moved out' }} @date($movement->date)
                        {{-- inline-block keeps the row's strike-through off the reason. --}}
                        @if ($stay->withdrawn_at !== null)<br><span class="inline-block whitespace-normal">Withdrawn: {{ $stay->withdrawal_reason }}</span>@endif
                    </td>
                    <td>{{ $movement->by }}@if ($movement->as !== 'system') <span class="text-bend-soft">as {{ $movement->as }}</span>@endif</td>
                </tr>
            @empty
                <tr><td colspan="7" class="text-bend-soft">No move was recorded in this period.</td></tr>
            @endforelse
        </tbody>
    </x-table>
@endsection
