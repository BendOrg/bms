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
            class="min-w-60 flex-1 rounded-lg border border-field-border bg-surface px-3 py-1.5 text-base"
            hx-get="{{ route('register.search', [], false) }}" hx-trigger="input changed delay:400ms, search" hx-sync="this:replace" hx-target="#lot-rows" hx-swap="innerHTML">
        <x-button>Search</x-button>
        @can('view-contacts')
            <x-button :href="route('register.residents-csv', [], false)" variant="secondary">Download (CSV)</x-button>
        @endcan
        @can('view-roll')
            <x-button :href="route('register.roll', [], false)" variant="secondary">NA Roll</x-button>
        @endcan
        @can('manage-groups')
            <x-button :href="route('register.groups.index', [], false)" variant="secondary">Community groups</x-button>
        @endcan
        @can('edit-register')
            <x-button :href="route('register.lots.create', [], false)" variant="secondary">Add a lot</x-button>
        @endcan
    </form>

    <x-table label="Lots">
        <thead>
            <tr><th>Lot</th><th>Unit ent.</th><th>Households</th><th>Owner</th><th>Living there now</th><th>Agreement</th></tr>
        </thead>
        <tbody id="lot-rows">
            @include('register::partials.lot-rows')
        </tbody>
    </x-table>

    <x-help class="mt-3">Facts only: who lives where and since when. Each rule (levies, electricity, work hours) applies its own definition of a resident.</x-help>
@endsection
