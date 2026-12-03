@extends('layouts.app')
@section('title', 'Who lives where')
@section('content')
    <x-page-heading>Who lives where</x-page-heading>

    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif

    <div class="mb-5 flex flex-wrap gap-3">
        <x-tile label="lots">{{ $tiles['lots'] }}</x-tile>
        <x-tile label="households">{{ $tiles['households'] }}</x-tile>
        <x-tile label="residents now">{{ $tiles['residents'] }}</x-tile>
        <x-tile label="households empty" :warn="$tiles['empty_households'] > 0">{{ $tiles['empty_households'] }}</x-tile>
        @can('final-accounts')
            <x-tile label="final accounts to do" href="/register/final-accounts" :warn="$tiles['final_accounts'] > 0">{{ $tiles['final_accounts'] }}</x-tile>
        @else
            <x-tile label="final accounts to do" :warn="$tiles['final_accounts'] > 0">{{ $tiles['final_accounts'] }}</x-tile>
        @endcan
        @can('edit-register')
            <x-tile label="corrections to check" href="/register/corrections" :warn="$tiles['corrections'] > 0">{{ $tiles['corrections'] }}</x-tile>
        @endcan
        <x-tile label="residents still to check their details" :warn="$tiles['unconfirmed'] > 0">{{ $tiles['unconfirmed'] }}</x-tile>
    </div>

    <form method="GET" action="/register" class="mb-4 flex flex-wrap items-center gap-2" role="search">
        <input type="search" name="q" value="{{ $search }}" placeholder="Search a name or house number" aria-label="Search a name or house number"
            class="min-w-60 flex-1 rounded-lg border border-bend-line bg-white px-3 py-1.5"
            hx-get="/register/search" hx-trigger="input changed delay:250ms, search" hx-target="#lot-rows" hx-swap="innerHTML">
        <x-button>Search</x-button>
        @can('view-contacts')
            <a href="/register/residents.csv" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-3 py-1.5 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light">Download (CSV)</a>
        @endcan
        @can('edit-register')
            <a href="/register/lots/create" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-3 py-1.5 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light">Add a lot</a>
        @endcan
    </form>

    <x-table>
        <thead>
            <tr><th>Lot</th><th>House</th><th>Unit ent.</th><th>Households</th><th>Owner</th><th>Living there now</th><th>Agreement</th></tr>
        </thead>
        <tbody id="lot-rows">
            @include('register::partials.lot-rows')
        </tbody>
    </x-table>

    <p class="mt-3 text-sm text-bend-soft">Facts only: who lives where and since when. Each rule (levies, electricity, work hours) applies its own definition of a resident.</p>
@endsection
