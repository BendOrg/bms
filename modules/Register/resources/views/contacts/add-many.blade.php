@extends('layouts.app')
@section('title', 'Add contacts')
@section('content')
    <p class="text-sm text-bend-soft"><a href="{{ route('register.contacts.index', [], false) }}">Contacts</a> › Add many</p>
    <x-page-heading>Add contacts</x-page-heading>

    <x-card tone="teal" class="max-w-3xl">
        <form method="POST" action="{{ route('register.contacts.add-many.store', [], false) }}" class="space-y-3">
            @csrf
            <p class="text-sm text-bend-soft">One contact per line: <code>first name, last name, email, access groups</code>. Access groups are one or more of the keys below, separated by spaces, or <code>none</code> for a contact without a log-in. A contact with access groups gets a log-in as a user in those groups and an invitation by email; only a system admin can give log-ins. One with none needs no email. Every line is checked first; if any line is wrong, nobody is added.</p>
            <p class="text-sm text-bend-soft">Keys: @foreach ($groups as $accessGroup)<code>{{ $accessGroup->key }}</code> ({{ $accessGroup->name }})@if (! $loop->last), @endif @endforeach</p>
            <x-field type="textarea" name="batch" rows="8" required full class="font-mono" aria-label="Contacts, one per line" :error="null"></x-field>
            @error('batch')
                <ul class="list-disc pl-5 text-sm text-red-700">
                    @foreach ($errors->get('batch') as $message)<li>{{ $message }}</li>@endforeach
                </ul>
            @enderror
            <div class="flex gap-2">
                <x-button>Add and send invitations</x-button>
                <a href="{{ route('register.contacts.index', [], false) }}" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-3 py-1.5 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light no-underline">Cancel</a>
            </div>
        </form>
    </x-card>
@endsection
