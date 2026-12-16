@extends('layouts.app')
@section('title', 'Edit household '.$household->label)
@section('content')
    <p class="text-sm text-bend-soft"><a href="/register/lots/{{ $household->lot_id }}" class="text-bend-teal underline">Lot {{ $household->lot->lot_no }}</a> › Edit household</p>
    <x-page-heading>Edit household {{ $household->label }}</x-page-heading>

    @if ($errors->any())
        <x-flash warn>
            <ul class="list-disc pl-5">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
        </x-flash>
    @endif

    <x-card tone="teal" class="max-w-2xl">
        <form method="POST" action="/register/households/{{ $household->id }}/edit" class="flex flex-col gap-4">
            @csrf
            @method('PATCH')
            <x-input label="Label" name="label" required maxlength="60" :value="old('label', $household->label)" />
            <input type="hidden" name="pays_electricity" value="0">
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="pays_electricity" value="1" @checked(old('pays_electricity', $household->pays_electricity))> Pays electricity</label>
            <div class="flex gap-2">
                <x-button>Save</x-button>
                <a href="/register/lots/{{ $household->lot_id }}" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-3 py-1.5 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light">Cancel</a>
            </div>
        </form>
    </x-card>

    <x-card class="mt-6 max-w-2xl">
        <x-section-heading>Withdraw this household</x-section-heading>
        @if ($blockers !== [])
            <p class="mb-1 text-sm text-bend-soft">Only a household added by mistake is withdrawn, and only once nothing hangs off it:</p>
            <ul class="list-disc pl-5 text-sm text-bend-soft">@foreach ($blockers as $blocker)<li>{{ $blocker }}</li>@endforeach</ul>
        @else
            <p class="mb-2 text-sm text-bend-soft">For a household added by mistake. Nothing is deleted: it is kept, marked withdrawn, with your reason.</p>
            @include('register::partials.withdraw', ['action' => "/register/households/{$household->id}/withdraw", 'what' => 'household '.$household->label])
        @endif
    </x-card>
@endsection
