@extends('layouts.app')
@section('title', 'Add a lot')
@section('content')
    <p class="text-sm text-bend-soft"><a href="{{ route('register.overview', [], false) }}">Residents</a> › Add a lot</p>
    <x-page-heading>Add a lot</x-page-heading>

    <x-flash-messages />

    <x-card tone="teal" class="max-w-2xl">
        <form method="POST" action="{{ route('register.lots.store', [], false) }}" class="flex flex-col gap-4">
            @csrf
            @include('register::partials.lot-fields', ['lot' => null])
            <x-field label="First household" name="household_label" required maxlength="60" :error="null" />
            <p class="-mt-2 text-sm text-bend-soft">Every lot has at least one household, such as "House 9" or "4a". Add more on the lot's page.</p>
            <div class="flex gap-2">
                <x-button>Save</x-button>
                <a href="{{ route('register.overview', [], false) }}" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-3 py-1.5 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light no-underline">Cancel</a>
            </div>
        </form>
    </x-card>
@endsection
