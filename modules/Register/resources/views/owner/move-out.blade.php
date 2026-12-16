@extends('layouts.app')
@section('title', $occupancy->contact->name.' is moving out')
@section('content')
    <p class="text-sm text-bend-soft"><a href="/register/lots/{{ $lot->id }}">Lot {{ $lot->lot_no }}</a> › Moving out</p>
    <x-page-heading>{{ $occupancy->contact->name }} is moving out</x-page-heading>

    <x-flash-messages />

    <x-card tone="amber" class="max-w-2xl">
        <form method="POST" action="/my-lots/{{ $lot->id }}/stays/{{ $occupancy->id }}/move-out" class="flex flex-col gap-4">
            @csrf
            <p class="text-sm">{{ $occupancy->contact->name }} has lived in {{ $occupancy->household->label }} since @date($occupancy->moved_in).</p>
            <x-field label="Moving-out date" type="date" name="moved_out" required :value="$today" min="{{ $occupancy->moved_in->toDateString() }}" max="{{ $today }}" :error="null" />
            <x-field label="Note for the final account (optional)" type="textarea" name="notes" personal-note rows="2" maxlength="1000" full :error="null"></x-field>
            <p class="text-sm text-bend-soft">They stay on the records as a former resident. The finance team gets a final account to do.</p>
            <div class="flex gap-2">
                <x-button>Save</x-button>
                <a href="/register/lots/{{ $lot->id }}" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-3 py-1.5 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light no-underline">Cancel</a>
            </div>
        </form>
    </x-card>
@endsection
