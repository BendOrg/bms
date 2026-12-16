@extends('layouts.app')
@section('title', 'Add a contact')
@section('content')
    <p class="text-sm text-bend-soft"><a href="{{ route('register.contacts.index', [], false) }}">Contacts</a> › Add a contact</p>
    <x-page-heading>Add a contact</x-page-heading>

    <x-flash-messages />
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
            <p class="text-sm text-bend-soft">A new contact has no log-in. Give them one on their page once they are added.</p>
            <div class="flex gap-2">
                <x-button>{{ session('namesakes') ? 'Add anyway' : 'Add' }}</x-button>
                <a href="{{ route('register.contacts.index', [], false) }}" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-3 py-1.5 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light no-underline">Cancel</a>
            </div>
        </form>
    </x-card>
@endsection
