@extends('layouts.app')
@section('title', 'Add contacts')
@section('flash-except', 'batch')
@section('content')
    <x-breadcrumb :trail="[['Contacts', route('register.contacts.index', [], false)]]">Add many</x-breadcrumb>
    <x-page-heading>Add contacts</x-page-heading>

    <x-card tone="teal" class="max-w-3xl">
        <form method="POST" action="{{ route('register.contacts.add-many.store', [], false) }}" class="space-y-3">
            @csrf
            <x-help>One contact per line: <code>first name, last name, email, access groups</code>. Access groups are one or more of the keys below, separated by spaces, or <code>none</code> for a contact without a log-in. A contact with access groups gets a log-in as a user in those groups and an invitation by email; only a system admin can give log-ins. One with none needs no email. Every line is checked first; if any line is wrong, nobody is added.</x-help>
            <x-help>Keys: @foreach ($groups as $accessGroup)<code>{{ $accessGroup->key }}</code> ({{ $accessGroup->name }})@if (! $loop->last), @endif @endforeach</x-help>
            {{-- :error="null": The batch's errors, one for each wrong line, are listed below the field (#215). --}}
            <x-field type="textarea" name="batch" rows="8" required full class="font-mono" aria-label="Contacts, one per line" :error="null"></x-field>
            @error('batch')
                <ul class="list-disc pl-5 text-sm text-danger">
                    @foreach ($errors->get('batch') as $message)<li>{{ $message }}</li>@endforeach
                </ul>
            @enderror
            <x-form-actions>
                <x-button>Add and send invitations</x-button>
                <x-button :href="route('register.contacts.index', [], false)" variant="secondary">Cancel</x-button>
            </x-form-actions>
        </form>
    </x-card>
@endsection
