@extends('layouts.app')
@section('title', 'Edit '.$contact->name)
@section('content')
    <p class="text-sm text-bend-soft"><a href="{{ route('register.contacts.index', [], false) }}">Contacts</a> › <a href="{{ route('register.contacts.show', $contact->id, false) }}">{{ $contact->name }}</a> › Edit</p>
    <x-page-heading>Edit {{ $contact->name }}</x-page-heading>

    <x-flash-messages />

    <x-card tone="teal" class="max-w-2xl">
        <form method="POST" action="{{ route('register.contacts.update', $contact->id, false) }}" class="flex flex-col gap-4">
            @csrf
            @method('PATCH')
            @include('register::contacts._fields', ['contact' => $contact])
            @if ($contact->hasLogin())
                <p class="text-sm text-bend-soft">The email is also their log-in. A system admin can change it here only until they have set a password; the old address gets a notice. A system admin changes the log-in on their page.</p>
            @endif
            {{-- An organisation joins no group; one it is still in shows, so it can be unticked. --}}
            @if (! $contact->isOrganisation() || $memberOf !== [])
                @include('register::partials.groups-field', ['groups' => $groups, 'memberOf' => $memberOf])
            @endif
            <p class="text-sm text-bend-soft">Changes are kept in the audit trail with the old and new values.</p>
            <div class="flex gap-2">
                <x-button>Save</x-button>
                <a href="{{ route('register.contacts.show', $contact->id, false) }}" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-3 py-1.5 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light no-underline">Cancel</a>
            </div>
        </form>
    </x-card>
@endsection
