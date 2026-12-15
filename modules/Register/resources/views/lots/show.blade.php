@extends('layouts.app')
@section('title', 'Lot '.$lot->lot_no)
@section('content')
    @can('view-register')
        <p class="text-sm text-bend-soft"><a href="/register" class="text-bend-teal underline">Residents</a> › Lot {{ $lot->lot_no }}</p>
    @endcan
    <x-page-heading>Lot {{ $lot->lot_no }}</x-page-heading>

    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif
    @if ($errors->any())
        <x-flash warn>
            <ul class="list-disc pl-5">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
        </x-flash>
    @endif

    <div class="flex flex-wrap gap-3">
        <x-tile label="Unit entitlement">{{ $lot->unit_entitlement }}</x-tile>
        <x-tile label="Registered households">{{ $lot->households_count }}</x-tile>
    </div>
    @if ($lot->notes)
        <p class="mt-3 text-sm text-bend-soft">{{ $lot->notes }}</p>
    @endif
    @can('edit-register')
        <p class="mt-3 flex flex-wrap gap-2">
            <a href="/register/lots/{{ $lot->id }}/edit" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-2 py-1 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light">Edit the lot</a>
            <a href="/register/lots/{{ $lot->id }}/owners" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-2 py-1 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light">Change the owner</a>
        </p>
    @endcan
    @if ($ownerControls && $households->isNotEmpty())
        <p class="mt-3 flex flex-wrap gap-2">
            <a href="/my-lots/{{ $lot->id }}/tenants/new" class="inline-flex items-center rounded-lg border border-transparent bg-bend-orange px-3 py-1.5 text-sm font-semibold text-white hover:bg-bend-orange-bright">Someone is moving in</a>
        </p>
    @endif

    <p class="mt-7 mb-3 text-sm print:hidden"><button type="button" data-sections-toggle class="text-bend-teal underline">Open all</button></p>
    @php
        $ownersNow = $owners->filter(fn ($o) => $o->owned_to === null || $o->owned_to->toDateString() > $today)->count();
    @endphp
    <x-collapsible-section tone="orange" id="owners"
        :summary="$ownersNow === 0 ? 'no owner now' : $ownersNow.' '.Str::plural('owner', $ownersNow).' now'">
    <x-slot:heading>Owners</x-slot:heading>
    <div class="flex flex-col gap-2">
        @forelse ($owners as $owner)
            @include('register::lots._owner', ['owner' => $owner])
        @empty
            <p class="text-sm text-bend-soft">No owner on record.</p>
        @endforelse
    </div>
    </x-collapsible-section>

    @if ($vacantShare)
        <p class="mb-3 text-sm">{{ $vacantShare->label }}, {{ $hoursPeriod->label() }}: {{ rtrim(rtrim(number_format($vacantShare->owed, 2), '0'), '.') }} h owed, {{ rtrim(rtrim(number_format($vacantShare->done, 2), '0'), '.') }} h done, {{ rtrim(rtrim(number_format($vacantShare->left, 2), '0'), '.') }} h left</p>
    @endif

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
            @include('register::lots._household', ['household' => $household])
        </x-card>
        </x-collapsible-section>
    @endforeach

    @can('edit-register')
        <x-collapsible-section tone="amber" id="add-household">
        <x-slot:heading>Add a household</x-slot:heading>
        <x-card tone="amber" class="max-w-2xl">
            <form method="POST" action="/register/lots/{{ $lot->id }}/households" class="flex flex-wrap items-end gap-3">
                @csrf
                <x-input label="Label (such as 4a)" name="label" required maxlength="60" />
                <input type="hidden" name="pays_electricity" value="0">
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="pays_electricity" value="1" checked> Pays electricity</label>
                @module('workhours')
                    <input type="hidden" name="does_work_hours" value="0">
                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="does_work_hours" value="1" checked> Does work hours</label>
                @endmodule
                <x-button>Add</x-button>
            </form>
        </x-card>
        </x-collapsible-section>
    @endcan
@endsection
