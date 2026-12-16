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

    <form method="GET" action="{{ route('register.contacts.index', [], false) }}" class="mb-4 flex flex-wrap items-center gap-2" role="search">
        <input type="search" name="q" value="{{ $search }}" placeholder="Search a name, organisation or email" aria-label="Search a name, organisation or email"
            class="min-w-60 flex-1 rounded-lg border border-bend-field bg-white px-3 py-1.5 text-base"
            hx-get="{{ route('register.contacts.search', [], false) }}" hx-trigger="input changed delay:250ms, search" hx-include="closest form" hx-target="#contact-rows" hx-swap="innerHTML">
        <select name="login" aria-label="Log-in" class="rounded-lg border border-bend-field bg-white px-2 py-1.5 text-base"
            hx-get="{{ route('register.contacts.search', [], false) }}" hx-trigger="change" hx-include="closest form" hx-target="#contact-rows" hx-swap="innerHTML">
            <option value="">Any log-in</option>
            @foreach ($logins as $option)
                <option value="{{ $option->value }}" @selected($login === $option)>{{ $option->label() }}</option>
            @endforeach
        </select>
        <select name="group" aria-label="Access group" class="rounded-lg border border-bend-field bg-white px-2 py-1.5 text-base"
            hx-get="{{ route('register.contacts.search', [], false) }}" hx-trigger="change" hx-include="closest form" hx-target="#contact-rows" hx-swap="innerHTML">
            <option value="">Any access group</option>
            @foreach ($groups as $option)
                <option value="{{ $option->key }}" @selected($group?->is($option))>{{ $option->name }}</option>
            @endforeach
        </select>
        <x-button>Search</x-button>
        @can('edit-register')
            <a href="{{ route('register.contacts.create', [], false) }}" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-3 py-1.5 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light no-underline">Add a contact</a>
        @endcan
        @can('add-contacts')
            <a href="{{ route('register.contacts.add-many', [], false) }}" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-3 py-1.5 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light no-underline">Add many</a>
        @endcan
    </form>

    <x-table>
        <thead>
            <tr><th>Name</th><th>Email</th><th>Log-in</th><th>Access groups</th></tr>
        </thead>
        <tbody id="contact-rows">
            @include('register::contacts._rows')
        </tbody>
    </x-table>
@endsection
