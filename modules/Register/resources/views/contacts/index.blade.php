@extends('layouts.app')
@section('title', 'Contacts')
@section('content')
    <x-page-heading>Contacts</x-page-heading>

    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif
    @if (session('warning'))
        <x-flash warn>{{ session('warning') }}</x-flash>
    @endif

    <form method="GET" action="/contacts" class="mb-4 flex flex-wrap items-center gap-2" role="search">
        <input type="search" name="q" value="{{ $search }}" placeholder="Search a name, organisation or email" aria-label="Search a name, organisation or email"
            class="min-w-60 flex-1 rounded-lg border border-bend-line bg-white px-3 py-1.5"
            hx-get="/contacts/search" hx-trigger="input changed delay:250ms, search" hx-include="closest form" hx-target="#contact-rows" hx-swap="innerHTML">
        <select name="level" aria-label="Log-in level" class="rounded-lg border border-bend-line bg-white px-2 py-1.5"
            hx-get="/contacts/search" hx-trigger="change" hx-include="closest form" hx-target="#contact-rows" hx-swap="innerHTML">
            <option value="">Any level</option>
            @foreach ($levels as $option)
                <option value="{{ $option->value }}" @selected($level === $option)>{{ $option->label() }}</option>
            @endforeach
        </select>
        <x-button>Search</x-button>
        @can('edit-register')
            <a href="/contacts/create" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-3 py-1.5 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light">Add a contact</a>
        @endcan
        @can('manage-logins')
            <a href="/contacts/add-many" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-3 py-1.5 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light">Add many</a>
        @endcan
    </form>

    <x-table>
        <thead>
            <tr><th>Name</th><th>Email</th><th>Log-in</th></tr>
        </thead>
        <tbody id="contact-rows">
            @include('register::contacts._rows')
        </tbody>
    </x-table>
@endsection
