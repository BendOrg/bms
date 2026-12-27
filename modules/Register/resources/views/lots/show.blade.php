@extends('layouts.app')
@section('title', 'Lot '.$lot->lot_no)
@section('content')
    @can('view-register')
        <x-breadcrumb :trail="[['Residents', route('register.overview', [], false)]]">Lot {{ $lot->lot_no }}</x-breadcrumb>
    @endcan
    <x-page-heading>Lot {{ $lot->lot_no }}</x-page-heading>


    <div class="flex flex-wrap gap-3">
        <x-tile label="Unit entitlement">{{ $lot->unit_entitlement }}</x-tile>
        <x-tile label="Registered households">{{ $lot->households_count }}</x-tile>
    </div>
    {{-- The lot notes are an officer's free text, as contact notes are (#192). --}}
    @if ($lot->notes && $history)
        <x-help class="mt-3">{{ $lot->notes }}</x-help>
    @endif
    @can('edit-register')
        <div class="mt-3 flex flex-wrap gap-2">
            <x-button :href="route('register.lots.edit', $lot->id, false)" variant="secondary" size="sm">Edit the lot</x-button>
            <x-button :href="route('register.lots.owners.create', $lot->id, false)" variant="secondary" size="sm">Change the owner</x-button>
            <x-dialog id="add-household" title="Add a household" trigger="Add a household" button>
                <form method="POST" action="{{ route('register.lots.households.store', $lot->id, false) }}" class="flex flex-col gap-3">
                    @csrf
                    <input type="hidden" name="dialog" value="add-household">
                    <x-field label="Label (such as 4a)" name="label" required maxlength="60" full :old="false" :returned="old('dialog') === 'add-household'" />
                    <input type="hidden" name="pays_electricity" value="0">
                    <x-checkbox name="pays_electricity" value="1" checked class="text-sm">Pays electricity</x-checkbox>
                    <x-form-actions>
                        <x-button size="sm">Add</x-button>
                        <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                    </x-form-actions>
                </form>
            </x-dialog>
        </div>
    @endcan
    @if ($ownerControls && $households->isNotEmpty())
        <p class="mt-3 flex flex-wrap gap-2">
            <x-button :href="route('register.my-lots.tenants.create', $lot->id, false)">Someone is moving in</x-button>
        </p>
    @endif

    <p class="mt-7 mb-3 print:hidden"><x-button type="button" variant="secondary" size="sm" data-sections-toggle>Open all</x-button></p>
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
    @pageSlot('register.lot', ['lot' => $lotRecord])

    @foreach ($households as $household)
        @php($tone = ['teal', 'leaf'][$loop->index % 2])
        <x-collapsible-section :tone="$tone" id="household-{{ $household->id }}"
            :summary="$cards[$household->id]->livingNow === 0 ? 'nobody living here' : $cards[$household->id]->livingNow.' living here'">
        <x-slot:heading>Household {{ $household->label }}</x-slot:heading>
        <x-card :tone="$tone">
            @include('register::lots._household', ['household' => $household, 'card' => $cards[$household->id]])
        </x-card>
        </x-collapsible-section>
    @endforeach
@endsection
