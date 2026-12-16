@extends('layouts.app')
@section('title', 'Someone is moving in')
@section('content')
    <p class="text-sm text-bend-soft"><a href="{{ route('register.lots.show', $lot->id, false) }}">Lot {{ $lot->lot_no }}</a> › Someone is moving in</p>
    <x-page-heading>Someone is moving in</x-page-heading>

    <x-flash-messages />

    <x-card tone="teal" class="max-w-2xl">
        <form method="POST" action="{{ route('register.my-lots.tenants.lookup', $lot->id, false) }}" class="flex flex-col gap-4">
            @csrf
            <x-field label="Their email" type="email" name="email" required maxlength="255" full :error="null" />
            <p class="text-sm text-bend-soft">If they are already in BMS, the next step shows their name. Otherwise you enter their details.</p>
            <div class="flex gap-2">
                <x-button>Next</x-button>
                <a href="{{ route('register.lots.show', $lot->id, false) }}" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-3 py-1.5 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light no-underline">Cancel</a>
            </div>
        </form>
    </x-card>
@endsection
