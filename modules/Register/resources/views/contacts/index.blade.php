@extends('layouts.app')
@section('title', 'Contacts')
@section('content')
    <x-page-heading>Contacts</x-page-heading>


    <form method="GET" action="{{ route('register.contacts.index', [], false) }}" class="mb-4 flex flex-wrap items-center gap-2" role="search">
        <x-input type="search" name="q" :value="$search" placeholder="Search a name, organisation or email" aria-label="Search a name, organisation or email" class="min-w-60 flex-1"
            hx-get="{{ route('register.contacts.search', [], false) }}" hx-trigger="input changed delay:250ms, search" hx-include="closest form" hx-sync="closest form:replace" hx-target="#contact-rows" hx-swap="innerHTML" />
        <x-input type="select" name="login" aria-label="Log-in"
            hx-get="{{ route('register.contacts.search', [], false) }}" hx-trigger="change" hx-include="closest form" hx-sync="closest form:replace" hx-target="#contact-rows" hx-swap="innerHTML">
            <option value="">Any log-in</option>
            @foreach ($logins as $option)
                <option value="{{ $option->value }}" @selected($login === $option)>{{ $option->label() }}</option>
            @endforeach
        </x-input>
        <x-input type="select" name="group" aria-label="Access group"
            hx-get="{{ route('register.contacts.search', [], false) }}" hx-trigger="change" hx-include="closest form" hx-sync="closest form:replace" hx-target="#contact-rows" hx-swap="innerHTML">
            <option value="">Any access group</option>
            @foreach ($groups as $option)
                <option value="{{ $option->key }}" @selected($group?->is($option))>{{ $option->name }}</option>
            @endforeach
        </x-input>
        <x-button>Search</x-button>
        @can('edit-register')
            <x-button :href="route('register.contacts.create', [], false)" variant="secondary">Add a contact</x-button>
        @endcan
        @can('add-contacts')
            <x-button :href="route('register.contacts.add-many', [], false)" variant="secondary">Add many</x-button>
        @endcan
    </form>

    <x-table label="Contacts">
        <thead>
            <tr><th>Name</th><th>Email</th><th>Log-in</th><th>Access groups</th></tr>
        </thead>
        <tbody id="contact-rows">
            @include('register::contacts._rows')
        </tbody>
    </x-table>
@endsection
