@extends('layouts.app')
@section('title', 'Residents')
@section('content')
    <x-page-heading>Residents</x-page-heading>

    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif

    <div class="mb-5 flex flex-wrap gap-3">
        <x-tile label="lots">{{ $tiles['lots'] }}</x-tile>
        <x-tile label="households">{{ $tiles['households'] }}</x-tile>
        <x-tile label="residents now">{{ $tiles['residents'] }}</x-tile>
        <x-tile label="households empty" :warn="$tiles['empty_households'] > 0">{{ $tiles['empty_households'] }}</x-tile>
        @can('view-final-accounts')
            <x-tile label="final accounts to do" href="{{ route('register.final-accounts.index', [], false) }}" :warn="$tiles['final_accounts'] > 0">{{ $tiles['final_accounts'] }}</x-tile>
        @else
            <x-tile label="final accounts to do" :warn="$tiles['final_accounts'] > 0">{{ $tiles['final_accounts'] }}</x-tile>
        @endcan
        <x-tile label="residents still to check their details" :warn="$tiles['unconfirmed'] > 0">{{ $tiles['unconfirmed'] }}</x-tile>
    </div>

    <form method="GET" action="{{ route('register.overview', [], false) }}" class="mb-4 flex flex-wrap items-center gap-2" role="search">
        <input type="search" name="q" value="{{ $search }}" placeholder="Search a name, lot or household" aria-label="Search a name, lot or household"
            class="min-w-60 flex-1 rounded-lg border border-bend-field bg-white px-3 py-1.5 text-base"
            hx-get="{{ route('register.search', [], false) }}" hx-trigger="input changed delay:400ms, search" hx-target="#lot-rows" hx-swap="innerHTML">
        <x-button>Search</x-button>
        @can('view-contacts')
            <a href="{{ route('register.residents-csv', [], false) }}" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-3 py-1.5 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light no-underline">Download (CSV)</a>
        @endcan
        @can('view-roll')
            <a href="{{ route('register.roll', [], false) }}" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-3 py-1.5 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light no-underline">NA Roll</a>
        @endcan
        @can('manage-groups')
            <a href="{{ route('register.groups.index', [], false) }}" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-3 py-1.5 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light">Community groups</a>
        @endcan
        @can('edit-register')
            <a href="{{ route('register.lots.create', [], false) }}" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-3 py-1.5 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light no-underline">Add a lot</a>
        @endcan
    </form>

    <x-table>
        <thead>
            <tr><th>Lot</th><th>Unit ent.</th><th>Households</th><th>Owner</th><th>Living there now</th><th>Agreement</th></tr>
        </thead>
        <tbody id="lot-rows">
            @include('register::partials.lot-rows')
        </tbody>
    </x-table>

    <p class="mt-3 text-sm text-bend-soft">Facts only: who lives where and since when. Each rule (levies, electricity, work hours) applies its own definition of a resident.</p>
@endsection
