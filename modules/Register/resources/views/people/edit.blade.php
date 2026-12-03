@extends('layouts.app')
@section('title', 'Edit '.$person->name())
@section('content')
    <p class="text-sm text-bend-soft"><a href="/register/people/{{ $person->id }}" class="text-bend-teal underline">{{ $person->name() }}</a> › Edit</p>
    <x-page-heading>Edit {{ $person->name() }}</x-page-heading>

    @if ($errors->any())
        <x-flash warn>
            <ul class="list-disc pl-5">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
        </x-flash>
    @endif

    <x-card tone="teal" class="max-w-2xl">
        <form method="POST" action="/register/people/{{ $person->id }}/edit" class="flex flex-col gap-4">
            @csrf
            @method('PATCH')
            @include('register::partials.person-fields', ['person' => $person])
            <div class="flex flex-wrap gap-2">
                <x-input label="Birth date (optional)" type="date" name="birth_date" :value="old('birth_date', $person->birth_date?->toDateString())" />
                <x-input label="Looked after by (optional)" type="select" name="carer_person_id">
                    <option value="">Nobody</option>
                    @foreach ($carers as $carer)
                        <option value="{{ $carer->id }}" @selected((string) old('carer_person_id', $person->carer_person_id) === (string) $carer->id)>{{ $carer->last_name }}, {{ $carer->first_name }}</option>
                    @endforeach
                </x-input>
            </div>
            <x-input label="Notes (optional)" type="textarea" name="notes" rows="2" maxlength="2000" full>{{ old('notes', $person->notes) }}</x-input>
            @include('register::partials.groups-field', ['groups' => $groups, 'memberOf' => $memberOf])
            <p class="text-sm text-bend-soft">Changes are kept in the audit trail with the old and new values. Birth dates are recorded as set, never the date.</p>
            <div class="flex gap-2">
                <x-button>Save</x-button>
                <a href="/register/people/{{ $person->id }}" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-3 py-1.5 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light">Cancel</a>
            </div>
        </form>
    </x-card>
@endsection
