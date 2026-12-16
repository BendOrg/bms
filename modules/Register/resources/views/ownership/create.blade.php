@extends('layouts.app')
@section('title', 'Change the owner of lot '.$lot->lot_no)
@section('content')
    <p class="text-sm text-bend-soft"><a href="{{ route('register.lots.show', $lot->id, false) }}">Lot {{ $lot->lot_no }}</a> › Change the owner</p>
    <x-page-heading>Change the owner of lot {{ $lot->lot_no }}</x-page-heading>

    <x-flash-messages />

    <x-card tone="teal" class="max-w-2xl">
        <form method="POST" action="{{ route('register.lots.owners.store', $lot->id, false) }}" class="flex flex-col gap-4">
            @csrf
            <p class="text-sm">
                Owner now:
                @forelse ($owners as $owner)
                    <b>{{ $owner->contact->name }}</b>{{ $loop->last ? '' : ',' }}
                @empty
                    <span class="text-bend-soft">nobody on record</span>
                @endforelse
            </p>

            <fieldset class="flex flex-col gap-1 rounded-lg border border-bend-line p-3">
                <legend class="px-1 text-sm font-semibold text-bend-teal-dark">What happens to the current owners</legend>
                <label class="flex items-center gap-2 text-sm"><input type="radio" name="mode" value="replace" @checked(old('mode', 'replace') === 'replace')> Replaces the current owners (they stop owning on the start date)</label>
                <label class="flex items-center gap-2 text-sm"><input type="radio" name="mode" value="add" @checked(old('mode') === 'add')> Also an owner (keeps the current owners)</label>
            </fieldset>

            <x-field label="New owner starts on" type="date" name="owned_from" required :value="$today" :max="$latest" :error="null" />
            <p class="-mt-2 text-sm text-bend-soft">With the first choice, whoever owns the lot now stops owning it on this day and stays on the lot page as a past owner.</p>

            <fieldset class="flex flex-col gap-2 rounded-lg border border-bend-line p-3">
                <legend class="px-1 text-sm font-semibold text-bend-teal-dark">Someone on record</legend>
                <label class="flex items-center gap-2 text-sm"><input type="radio" name="owner_kind" value="existing" @checked(old('owner_kind', 'existing') === 'existing')> The new owner is a person or organisation on record</label>
                <x-field label="Who" type="select" name="contact_id" full :error="null">
                    <option value="">Choose a person or organisation</option>
                    @foreach ($contacts as $contact)
                        <option value="{{ $contact->id }}" @selected((string) old('contact_id') === (string) $contact->id)>{{ $contact->isOrganisation() ? $contact->name : $contact->last_name.', '.$contact->first_name }}</option>
                    @endforeach
                </x-field>
            </fieldset>

            <fieldset class="flex flex-col gap-2 rounded-lg border border-bend-line p-3">
                <legend class="px-1 text-sm font-semibold text-bend-teal-dark">A new organisation</legend>
                <label class="flex items-center gap-2 text-sm"><input type="radio" name="owner_kind" value="new_organisation" @checked(old('owner_kind') === 'new_organisation')> The new owner is an organisation not yet on record</label>
                <x-field label="Name of the organisation" name="organisation_name" maxlength="120" full :error="null" />
                <p class="text-sm text-bend-soft">The person we write to at the organisation. Invoices go to them.</p>
                <x-field label="First name" name="first_name" maxlength="100" full :error="null" />
                <x-field label="Last name" name="last_name" maxlength="100" full :error="null" />
                <x-field label="Email (if known)" type="email" name="email" maxlength="255" full :error="null" />
            </fieldset>

            <x-field label="Agent for this owner (optional)" type="select" name="agency" full>
                <option value="">No agent</option>
                @foreach ($agencies as $agency)
                    <option value="{{ $agency->id }}" @selected((string) old('agency') === (string) $agency->id)>{{ $agency->name }}</option>
                @endforeach
            </x-field>
            <p class="-mt-2 text-sm text-bend-soft">The agency that receives notices for the owner. An agency not on the list is added on the lot page.</p>

            <div class="flex gap-2">
                <x-button>Save</x-button>
                <a href="{{ route('register.lots.show', $lot->id, false) }}" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-3 py-1.5 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light no-underline">Cancel</a>
            </div>
        </form>
    </x-card>
@endsection
