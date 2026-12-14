@extends('layouts.app')
@section('title', 'A tenant is moving in')
@section('content')
    <p class="text-sm text-bend-soft"><a href="/register/lots/{{ $lot->id }}" class="text-bend-teal underline">Lot {{ $lot->lot_no }}</a> › A tenant is moving in</p>
    <x-page-heading>A tenant is moving in</x-page-heading>

    @if ($errors->any())
        <x-flash warn>
            <ul class="list-disc pl-5">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
        </x-flash>
    @endif

    <x-card tone="teal" class="max-w-2xl">
        <form method="POST" action="/my-lots/{{ $lot->id }}/tenants/lookup" class="flex flex-col gap-4">
            @csrf
            <x-input label="Tenant's email" type="email" name="email" required maxlength="255" :value="old('email')" full />
            <p class="text-sm text-bend-soft">If the tenant is already in BMS, the next step shows their name. Otherwise you enter their details.</p>
            <div class="flex gap-2">
                <x-button>Next</x-button>
                <a href="/register/lots/{{ $lot->id }}" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-3 py-1.5 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light">Cancel</a>
            </div>
        </form>
    </x-card>
@endsection
