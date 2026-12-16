@extends('layouts.app')
@section('title', 'Add a lot')
@section('content')
    <x-breadcrumb :trail="[['Residents', route('register.overview', [], false)]]">Add a lot</x-breadcrumb>
    <x-page-heading>Add a lot</x-page-heading>

    <x-flash-messages />

    <x-card tone="teal" class="max-w-2xl">
        <form method="POST" action="{{ route('register.lots.store', [], false) }}" class="flex flex-col gap-4">
            @csrf
            @include('register::partials.lot-fields', ['lot' => null])
            <x-field label="First household" name="household_label" required maxlength="60" :error="null" />
            <x-help class="-mt-2">Every lot has at least one household, such as "House 9" or "4a". Add more on the lot's page.</x-help>
            <x-form-actions>
                <x-button>Save</x-button>
                <x-button :href="route('register.overview', [], false)" variant="secondary">Cancel</x-button>
            </x-form-actions>
        </form>
    </x-card>
@endsection
