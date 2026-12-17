@extends('layouts.app')
@section('title', 'Edit '.$contact->name)
@section('content')
    <x-breadcrumb :trail="[['Contacts', route('register.contacts.index', [], false)], [$contact->name, route('register.contacts.show', $contact->id, false)]]">Edit</x-breadcrumb>
    <x-page-heading>Edit {{ $contact->name }}</x-page-heading>

    <x-flash-messages />

    <x-card tone="teal" class="max-w-2xl">
        <form method="POST" action="{{ route('register.contacts.update', $contact->id, false) }}" class="flex flex-col gap-4">
            @csrf
            @method('PATCH')
            @include('register::contacts._fields', ['contact' => $contact])
            {{-- Ruling G3, #313 and #316: who may move the log-in email here; a system admin's move waits for the person to confirm it. --}}
            @if ($emailMove === 'invitation')
                <x-help>The email is also their log-in. A system admin can change it here until they have set a password; the old address gets a notice. A system admin changes the log-in on their page.</x-help>
            @elseif ($emailMove === 'admin')
                <x-help>The email is also their log-in, and they have set a password. If you change it, give a reason. Nothing changes yet: we mail a link to the new address, and their log-in moves there once they open it and type their password (and their two-step code, if they use one). The old address gets a notice. Until then they log in as before. Their password stays the same.</x-help>
                @if ($waitingEmail !== null)
                    <x-help>Waiting for them to confirm: a change to {{ $waitingEmail['new'] }}, asked {{ \Modules\Core\Pages\Format::dateTime($waitingEmail['asked_at']) }}. A new change replaces it.</x-help>
                @endif
                <x-field label="Reason for changing their log-in email (only if you change it)" name="email_reason" maxlength="200" full autocomplete="off" help="The reason goes in the audit trail and in the mails to the old and the new address." />
            @elseif ($emailRefusal !== null)
                <x-help>{{ $emailRefusal }}</x-help>
            @endif
            {{-- An organisation joins no group; one it is still in shows, so it can be unticked. --}}
            @if (! $contact->isOrganisation() || $memberOf !== [])
                @include('register::partials.groups-field', ['groups' => $groups, 'memberOf' => $memberOf])
            @endif
            <x-help>Changes are kept in the audit trail with the old and new values.</x-help>
            <x-form-actions>
                <x-button>Save</x-button>
                <x-button :href="route('register.contacts.show', $contact->id, false)" variant="secondary">Cancel</x-button>
            </x-form-actions>
        </form>
    </x-card>
@endsection
