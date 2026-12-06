@extends('layouts.app')
@section('title', 'Add a person')
@section('content')
    <p class="text-sm text-bend-soft"><a href="/register" class="text-bend-teal underline">Who lives where</a> › Add a person</p>
    <x-page-heading>Add a person</x-page-heading>

    @if ($errors->any())
        <x-flash warn>
            <ul class="list-disc pl-5">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
        </x-flash>
    @endif
    @if (session('namesakes'))
        <x-flash warn>
            Someone with this name is already in the register:
            @foreach (session('namesakes') as $namesake)
                <a href="/register/people/{{ $namesake['id'] }}" class="text-bend-teal underline">{{ $namesake['name'] }}</a>@if (! $loop->last), @endif
            @endforeach.
            If this is a different person, press Add anyway.
        </x-flash>
    @endif

    <x-card tone="teal" class="max-w-2xl">
        <form method="POST" action="/register/people/create" class="flex flex-col gap-4">
            @csrf
            @if (session('namesakes'))
                <input type="hidden" name="confirm_duplicate" value="1">
            @endif
            @include('register::partials.person-fields', ['person' => null])
            <div class="flex flex-wrap gap-2">
                <x-input label="Birth date (optional)" type="date" name="birth_date" :value="old('birth_date')" />
                <x-input label="Looked after by (optional)" type="select" name="carer_contact_id">
                    <option value="">Nobody</option>
                    @foreach ($carers as $carer)
                        <option value="{{ $carer->id }}" @selected((string) old('carer_contact_id') === (string) $carer->id)>{{ $carer->last_name }}, {{ $carer->first_name }}</option>
                    @endforeach
                </x-input>
            </div>
            <div class="flex gap-2">
                <x-button>{{ session('namesakes') ? 'Add anyway' : 'Add' }}</x-button>
                <a href="/register" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-3 py-1.5 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light">Cancel</a>
            </div>
        </form>
    </x-card>
@endsection
