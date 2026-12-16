@extends('layouts.app')
@section('title', 'Someone is moving in')
@section('content')
    <x-breadcrumb :trail="[['Lot '.$lot->lot_no, route('register.lots.show', $lot->id, false)]]">Someone is moving in</x-breadcrumb>
    <x-page-heading>Someone is moving in</x-page-heading>

    <x-flash-messages />

    <x-card tone="teal" class="max-w-2xl">
        <form method="POST" action="{{ route('register.my-lots.tenants.lookup', $lot->id, false) }}" class="flex flex-col gap-4">
            @csrf
            <x-field label="Their email" type="email" name="email" required maxlength="255" full :error="null" />
            <x-help>If they are already in BMS, the next step shows their name. Otherwise you enter their details.</x-help>
            <x-form-actions>
                <x-button>Next</x-button>
                <x-button :href="route('register.lots.show', $lot->id, false)" variant="secondary">Cancel</x-button>
            </x-form-actions>
        </form>
    </x-card>
@endsection
