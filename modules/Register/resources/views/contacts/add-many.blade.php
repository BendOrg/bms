@extends('layouts.app')
@section('title', 'Add contacts')
@section('content')
    <p class="text-sm text-bend-soft"><a href="/contacts" class="text-bend-teal underline">Contacts</a> › Add many</p>
    <x-page-heading>Add contacts</x-page-heading>

    <x-card tone="teal" class="max-w-3xl">
        <form method="POST" action="/contacts/add-many" class="space-y-3">
            @csrf
            <p class="text-sm text-bend-soft">One contact per line: <code>first name, last name, email, level</code>. Levels: none (no log-in), {{ collect($levels)->map->label()->implode(', ') }}. A contact with a level gets a log-in and an invitation by email; one with level none needs no email. Every line is checked first; if any line is wrong, nobody is added.</p>
            <x-input type="textarea" name="batch" rows="8" required full class="font-mono" aria-label="Contacts, one per line">{{ old('batch') }}</x-input>
            @error('batch')
                <ul class="list-disc pl-5 text-sm text-red-700">
                    @foreach ($errors->get('batch') as $message)<li>{{ $message }}</li>@endforeach
                </ul>
            @enderror
            <div class="flex gap-2">
                <x-button>Add and send invitations</x-button>
                <a href="/contacts" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-3 py-1.5 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light">Cancel</a>
            </div>
        </form>
    </x-card>
@endsection
