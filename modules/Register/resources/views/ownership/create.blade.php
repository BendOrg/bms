@extends('layouts.app')
@section('title', 'Change the owner of lot '.$lot->lot_no)
@section('content')
    <x-breadcrumb :trail="[['Lot '.$lot->lot_no, route('register.lots.show', $lot->id, false)]]">Change the owner</x-breadcrumb>
    <x-page-heading>Change the owner of lot {{ $lot->lot_no }}</x-page-heading>


    <x-card tone="teal" class="max-w-2xl">
        <form method="POST" action="{{ route('register.lots.owners.store', $lot->id, false) }}" class="flex flex-col gap-4">
            @csrf
            <p class="text-sm">
                Owner now:
                @forelse ($owners as $owner)
                    <b>{{ $owner->contact->name }}</b>{{ $loop->last ? '' : ',' }}
                @empty
                    <span class="text-muted">nobody on record</span>
                @endforelse
            </p>

            <x-fieldset legend="What happens to the current owners" gap="1">
                <x-radio name="mode" value="replace" :checked="old('mode', 'replace') === 'replace'" class="text-sm">Replaces the current owners (they stop owning on the start date)</x-radio>
                <x-radio name="mode" value="add" :checked="old('mode') === 'add'" class="text-sm">Also an owner (keeps the current owners)</x-radio>
            </x-fieldset>

            <x-field label="New owner starts on" type="date" name="owned_from" required :value="$today" :max="$latest" />
            <x-help class="-mt-2">With the first choice, whoever owns the lot now stops owning it on this day and stays on the lot page as a past owner.</x-help>

            <x-fieldset legend="Someone on record">
                <x-radio name="owner_kind" value="existing" :checked="old('owner_kind', 'existing') === 'existing'" class="text-sm">The new owner is a person or organisation on record</x-radio>
                <x-field label="Who" type="select" name="contact_id" needed="for someone on record" full>
                    <option value="">Choose a person or organisation</option>
                    @foreach ($contacts as $contact)
                        <option value="{{ $contact->id }}" @selected((string) old('contact_id') === (string) $contact->id)>{{ $contact->isOrganisation() ? $contact->name : $contact->last_name.', '.$contact->first_name }}</option>
                    @endforeach
                </x-field>
            </x-fieldset>

            <x-fieldset legend="A new organisation">
                <x-radio name="owner_kind" value="new_organisation" :checked="old('owner_kind') === 'new_organisation'" class="text-sm">The new owner is an organisation not yet on record</x-radio>
                <x-field label="Name of the organisation" name="organisation_name" needed="for a new organisation" maxlength="120" full />
                <x-help>The person we write to at the organisation. Invoices go to them.</x-help>
                <x-field label="First name" name="first_name" needed="for a new organisation" maxlength="100" full />
                <x-field label="Last name" name="last_name" needed="for a new organisation" maxlength="100" full />
                <x-field label="Email (if known)" type="email" name="email" maxlength="255" full />
            </x-fieldset>

            <x-field label="Agent for this owner (optional)" type="select" name="agency" full>
                <option value="">No agent</option>
                @foreach ($agencies as $agency)
                    <option value="{{ $agency->id }}" @selected((string) old('agency') === (string) $agency->id)>{{ $agency->name }}</option>
                @endforeach
            </x-field>
            <x-help class="-mt-2">The agency that receives notices for the owner. An agency not on the list is added on the lot page.</x-help>

            <x-form-actions>
                <x-button>Save</x-button>
                <x-button :href="route('register.lots.show', $lot->id, false)" variant="secondary">Cancel</x-button>
            </x-form-actions>
        </form>
    </x-card>
@endsection
