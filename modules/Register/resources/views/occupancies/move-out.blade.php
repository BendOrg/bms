@extends('layouts.app')
@section('title', $occupancy->contact->name.' is moving out')
@section('content')
    <p class="text-sm text-bend-soft"><a href="{{ route('register.lots.show', $occupancy->household->lot_id, false) }}">Lot {{ $occupancy->household->lot->lot_no }}</a> › Moving out</p>
    <x-page-heading>{{ $occupancy->contact->name }} is moving out</x-page-heading>

    <x-flash-messages />

    <x-card tone="amber" class="max-w-2xl">
        <form method="POST" action="{{ route('register.occupancies.move-out.store', $occupancy->id, false) }}" class="flex flex-col gap-4">
            @csrf
            <p class="text-sm">{{ $occupancy->contact->name }} has lived in {{ $occupancy->household->label }} since @date($occupancy->moved_in).</p>
            <x-field label="Moving-out date" type="date" name="moved_out" required :value="$today" min="{{ $occupancy->moved_in->toDateString() }}" max="{{ $today }}" :error="null" />
            @if ($needsFinalAccount)
                <x-field label="Note for the final account (optional)" type="textarea" name="notes" personal-note rows="2" maxlength="1000" full :error="null"></x-field>
                <p class="text-sm text-bend-soft">They stay on the records as a former resident. A final account goes on the list of final accounts to do.</p>
            @else
                <p class="text-sm text-bend-soft">They stay on the records as a former resident. A short stay needs no final account.</p>
            @endif
            <div class="flex gap-2">
                <x-button>Save</x-button>
                <a href="{{ route('register.lots.show', $occupancy->household->lot_id, false) }}" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-3 py-1.5 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light no-underline">Cancel</a>
            </div>
        </form>
    </x-card>
@endsection
