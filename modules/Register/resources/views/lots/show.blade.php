@extends('layouts.app')
@section('title', 'Lot '.$lot->lot_no)
@section('content')
    @can('view-register')
        <x-breadcrumb :trail="[['Residents', route('register.overview', [], false)]]">Lot {{ $lot->lot_no }}</x-breadcrumb>
    @endcan
    <x-page-heading>Lot {{ $lot->lot_no }}</x-page-heading>

    <x-flash-messages />

    <div class="flex flex-wrap gap-3">
        <x-tile label="Unit entitlement">{{ $lot->unit_entitlement }}</x-tile>
        <x-tile label="Registered households">{{ $lot->households_count }}</x-tile>
    </div>
    {{-- The lot notes are an officer's free text, as contact notes are (#192). --}}
    @if ($lot->notes && $history)
        <x-help class="mt-3">{{ $lot->notes }}</x-help>
    @endif
    @can('edit-register')
        <p class="mt-3 flex flex-wrap gap-2">
            <x-button :href="route('register.lots.edit', $lot->id, false)" variant="secondary" size="sm">Edit the lot</x-button>
            <x-button :href="route('register.lots.owners.create', $lot->id, false)" variant="secondary" size="sm">Change the owner</x-button>
        </p>
    @endcan
    @if ($ownerControls && $households->isNotEmpty())
        <p class="mt-3 flex flex-wrap gap-2">
            <x-button :href="route('register.my-lots.tenants.create', $lot->id, false)">Someone is moving in</x-button>
        </p>
    @endif

    <p class="mt-7 mb-3 text-sm print:hidden"><x-link data-sections-toggle>Open all</x-link></p>
    @php
        $ownersNow = $owners->filter(fn ($o) => $o->isOwningOn($today))->count();
    @endphp
    <x-collapsible-section tone="orange" id="owners"
        :summary="$ownersNow === 0 ? 'no owner now' : $ownersNow.' '.Str::plural('owner', $ownersNow).' now'">
    <x-slot:heading>Owners</x-slot:heading>
    <div class="flex flex-col gap-2">
        @forelse ($owners as $owner)
            @include('register::lots._owner', ['owner' => $owner])
        @empty
            <x-empty>No owner on record.</x-empty>
        @endforelse
    </div>
    </x-collapsible-section>

    {{-- Other modules' facts about the whole lot (Work hours: the vacant lot share). --}}
    @pageSlot('register.lot', ['lot' => \Modules\Register\Api\RegisterReader::lotOf($lot)])

    @foreach ($households as $household)
        @php
            $livingNow = $household->occupancies->filter(fn ($o) => $o->moved_in->toDateString() <= $today
                && ($o->moved_out === null || $o->moved_out->toDateString() > $today))->count();
            $tone = ['teal', 'leaf'][$loop->index % 2];
        @endphp
        <x-collapsible-section :tone="$tone" id="household-{{ $household->id }}"
            :summary="$livingNow === 0 ? 'nobody living here' : $livingNow.' living here'">
        <x-slot:heading>Household {{ $household->label }}</x-slot:heading>
        <x-card :tone="$tone">
            @include('register::lots._household', ['household' => $household, 'card' => $cards[$household->id]])
        </x-card>
        </x-collapsible-section>
    @endforeach

    @can('edit-register')
        <x-collapsible-section tone="amber" id="add-household">
        <x-slot:heading>Add a household</x-slot:heading>
        <x-card tone="amber" class="max-w-2xl">
            <form method="POST" action="{{ route('register.lots.households.store', $lot->id, false) }}" class="flex flex-wrap items-end gap-3">
                @csrf
                <x-field label="Label (such as 4a)" name="label" required maxlength="60" :error="null" :old="false" />
                <input type="hidden" name="pays_electricity" value="0">
                <x-checkbox name="pays_electricity" value="1" checked class="text-sm">Pays electricity</x-checkbox>
                <x-button>Add</x-button>
            </form>
        </x-card>
        </x-collapsible-section>
    @endcan
@endsection
