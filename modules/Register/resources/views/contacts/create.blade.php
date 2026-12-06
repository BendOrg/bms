@extends('layouts.app')
@section('title', 'Add a contact')
@section('content')
    <p class="text-sm text-bend-soft"><a href="/contacts" class="text-bend-teal underline">Contacts</a> › Add a contact</p>
    <x-page-heading>Add a contact</x-page-heading>

    @if ($errors->any())
        <x-flash warn>
            <ul class="list-disc pl-5">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
        </x-flash>
    @endif
    @if (session('namesakes'))
        <x-flash warn>
            Someone with this name is already a contact:
            @foreach (session('namesakes') as $namesake)
                <a href="/contacts/{{ $namesake['id'] }}" class="text-bend-teal underline">{{ $namesake['name'] }}</a>@if (! $loop->last), @endif
            @endforeach.
            If this is a different person, press Add anyway.
        </x-flash>
    @endif

    <x-card tone="teal" class="max-w-2xl">
        <form method="POST" action="/contacts" class="flex flex-col gap-4">
            @csrf
            @if (session('namesakes'))
                <input type="hidden" name="confirm_duplicate" value="1">
            @endif
            @include('register::contacts._fields', ['contact' => null])
            <p class="text-sm text-bend-soft">A new contact has no log-in. Give them one on their page once they are added.</p>
            <div class="flex gap-2">
                <x-button>{{ session('namesakes') ? 'Add anyway' : 'Add' }}</x-button>
                <a href="/contacts" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-3 py-1.5 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light">Cancel</a>
            </div>
        </form>
    </x-card>
@endsection
