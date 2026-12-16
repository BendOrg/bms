@extends('layouts.app')
@section('title', 'Edit household '.$household->label)
@section('content')
    <x-breadcrumb :trail="[['Lot '.$household->lot->lot_no, route('register.lots.show', $household->lot_id, false)]]">Edit household</x-breadcrumb>
    <x-page-heading>Edit household {{ $household->label }}</x-page-heading>

    <x-flash-messages />

    <x-card tone="teal" class="max-w-2xl">
        <form method="POST" action="{{ route('register.households.update', $household->id, false) }}" class="flex flex-col gap-4">
            @csrf
            @method('PATCH')
            <x-field label="Label" name="label" required maxlength="60" :value="$household->label" :error="null" />
            <input type="hidden" name="pays_electricity" value="0">
            <x-checkbox name="pays_electricity" value="1" :checked="old('pays_electricity', $household->pays_electricity)" class="text-sm">Pays electricity</x-checkbox>
            <x-form-actions>
                <x-button>Save</x-button>
                <x-button :href="route('register.lots.show', $household->lot_id, false)" variant="secondary">Cancel</x-button>
            </x-form-actions>
        </form>
    </x-card>

    <x-card class="mt-6 max-w-2xl">
        <x-section-heading>Withdraw this household</x-section-heading>
        @if ($blockers !== [])
            <x-help class="mb-1">Only a household added by mistake is withdrawn, and only once nothing hangs off it:</x-help>
            <ul class="list-disc pl-5 text-sm text-bend-soft">@foreach ($blockers as $blocker)<li>{{ $blocker }}</li>@endforeach</ul>
        @else
            <x-help class="mb-2">For a household added by mistake. Nothing is deleted: it is kept, marked withdrawn, with your reason.</x-help>
            @include('register::partials.withdraw', ['action' => route('register.households.withdraw', $household->id, false), 'what' => 'household '.$household->label])
        @endif
    </x-card>
@endsection
