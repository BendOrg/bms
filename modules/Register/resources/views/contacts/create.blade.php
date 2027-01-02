@extends('layouts.app')
@section('title', 'Add a contact')
@section('content')
    <x-breadcrumb :trail="[['Contacts', route('register.contacts.index', [], false)]]">Add a contact</x-breadcrumb>
    <x-page-heading>Add a contact</x-page-heading>

    @if (session('namesakes'))
        <x-flash warn>
            Someone with this name is already a contact:
            @foreach (session('namesakes') as $namesake)
                <a href="{{ route('register.contacts.show', $namesake['id'], false) }}">{{ $namesake['name'] }}</a>@if (! $loop->last), @endif
            @endforeach.
            If this is a different person, press Add anyway.
        </x-flash>
    @endif

    <x-card tone="teal" class="max-w-2xl">
        <form method="POST" action="{{ route('register.contacts.store', [], false) }}" class="flex flex-col gap-4">
            @csrf
            @if (session('namesakes'))
                <input type="hidden" name="confirm_duplicate" value="1">
            @endif
            @include('register::contacts._fields', ['contact' => null])
            <x-help>A new contact has no log-in. {{ $givesLogins ? 'Give them one on their page once they are added.' : 'If they need one, ask a system admin once they are added.' }}</x-help>
            <x-form-actions>
                <x-button>{{ session('namesakes') ? 'Add anyway' : 'Add' }}</x-button>
                <x-button :href="route('register.contacts.index', [], false)" variant="secondary">Cancel</x-button>
            </x-form-actions>
        </form>
    </x-card>
@endsection
