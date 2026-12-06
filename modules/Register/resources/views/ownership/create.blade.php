@extends('layouts.app')
@section('title', 'Change the owner of lot '.$lot->lot_no)
@section('content')
    <p class="text-sm text-bend-soft"><a href="/register/lots/{{ $lot->id }}" class="text-bend-teal underline">Lot {{ $lot->lot_no }}</a> › Change the owner</p>
    <x-page-heading>Change the owner of lot {{ $lot->lot_no }}</x-page-heading>

    @if ($errors->any())
        <x-flash warn>
            <ul class="list-disc pl-5">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
        </x-flash>
    @endif

    <x-card tone="teal" class="max-w-2xl">
        <form method="POST" action="/register/lots/{{ $lot->id }}/owners" class="flex flex-col gap-4">
            @csrf
            <p class="text-sm">
                Owner now:
                @forelse ($owners as $owner)
                    <b>{{ $owner->contact?->name ?? $owner->organisation->name }}</b>{{ $loop->last ? '' : ',' }}
                @empty
                    <span class="text-bend-soft">nobody on record</span>
                @endforelse
            </p>

            <fieldset class="flex flex-col gap-1 rounded-lg border border-bend-line p-3">
                <legend class="px-1 text-sm font-semibold text-bend-teal-dark">What happens to the current owners</legend>
                <label class="flex items-center gap-2 text-sm"><input type="radio" name="mode" value="replace" @checked(old('mode', 'replace') === 'replace')> Replaces the current owners (they stop owning on the start date)</label>
                <label class="flex items-center gap-2 text-sm"><input type="radio" name="mode" value="add" @checked(old('mode') === 'add')> Also an owner (keeps the current owners)</label>
            </fieldset>

            <x-input label="New owner starts on" type="date" name="owned_from" required :value="old('owned_from', $today)" />
            <p class="-mt-2 text-sm text-bend-soft">With the first choice, whoever owns the lot now stops owning it on this day and stays on the lot page as a past owner.</p>

            <fieldset class="flex flex-col gap-2 rounded-lg border border-bend-line p-3">
                <legend class="px-1 text-sm font-semibold text-bend-teal-dark">A person</legend>
                <label class="flex items-center gap-2 text-sm"><input type="radio" name="owner_kind" value="person" @checked(old('owner_kind', 'person') === 'person')> The new owner is a person</label>
                <x-input label="Who" type="select" name="contact_id" full>
                    <option value="">Choose a person</option>
                    @foreach ($people as $person)
                        <option value="{{ $person->id }}" @selected((string) old('contact_id') === (string) $person->id)>{{ $person->last_name }}, {{ $person->first_name }}</option>
                    @endforeach
                </x-input>
            </fieldset>

            <fieldset class="flex flex-col gap-2 rounded-lg border border-bend-line p-3">
                <legend class="px-1 text-sm font-semibold text-bend-teal-dark">An organisation</legend>
                <label class="flex items-center gap-2 text-sm"><input type="radio" name="owner_kind" value="organisation" @checked(old('owner_kind') === 'organisation')> The new owner is an organisation</label>
                <x-input label="Existing organisation" type="select" name="organisation_id" full>
                    <option value="">A new one (type its name below)</option>
                    @foreach ($organisations as $organisation)
                        <option value="{{ $organisation->id }}" @selected((string) old('organisation_id') === (string) $organisation->id)>{{ $organisation->name }}</option>
                    @endforeach
                </x-input>
                <x-input label="Name of a new organisation" name="organisation_name" maxlength="120" :value="old('organisation_name')" full />
                <x-input label="Contact person (for a new organisation)" type="select" name="organisation_contact_id" full>
                    <option value="">No contact person</option>
                    @foreach ($people as $person)
                        <option value="{{ $person->id }}" @selected((string) old('organisation_contact_id') === (string) $person->id)>{{ $person->last_name }}, {{ $person->first_name }}</option>
                    @endforeach
                </x-input>
            </fieldset>

            <div class="flex gap-2">
                <x-button>Save</x-button>
                <a href="/register/lots/{{ $lot->id }}" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-3 py-1.5 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light">Cancel</a>
            </div>
        </form>
    </x-card>
@endsection
