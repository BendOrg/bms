@extends('layouts.app')
@section('title', 'Add a lot')
@section('content')
    <p class="text-sm text-bend-soft"><a href="/register" class="text-bend-teal underline">Residents</a> › Add a lot</p>
    <x-page-heading>Add a lot</x-page-heading>

    @if ($errors->any())
        <x-flash warn>
            <ul class="list-disc pl-5">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
        </x-flash>
    @endif

    <x-card tone="teal" class="max-w-2xl">
        <form method="POST" action="/register/lots/create" class="flex flex-col gap-4">
            @csrf
            @include('register::partials.lot-fields', ['lot' => null])
            <x-input label="First household" name="household_label" required maxlength="60" :value="old('household_label')" />
            <p class="-mt-2 text-sm text-bend-soft">Every lot has at least one household, such as "House 9" or "4a". Add more on the lot's page.</p>
            <div class="flex gap-2">
                <x-button>Save</x-button>
                <a href="/register" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-3 py-1.5 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light">Cancel</a>
            </div>
        </form>
    </x-card>
@endsection
