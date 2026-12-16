@extends('layouts.app')
@section('title', 'Edit lot '.$lot->lot_no)
@section('content')
    <p class="text-sm text-bend-soft"><a href="/register/lots/{{ $lot->id }}" class="text-bend-teal underline">Lot {{ $lot->lot_no }}</a> › Edit</p>
    <x-page-heading>Edit lot {{ $lot->lot_no }}</x-page-heading>

    @if ($errors->any())
        <x-flash warn>
            <ul class="list-disc pl-5">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
        </x-flash>
    @endif

    <x-card tone="teal" class="max-w-2xl">
        <form method="POST" action="/register/lots/{{ $lot->id }}/edit" class="flex flex-col gap-4">
            @csrf
            @method('PATCH')
            @include('register::partials.lot-fields', ['lot' => $lot])
            <p class="text-sm text-bend-soft">Changes are kept in the audit trail with the old and new values.</p>
            <div class="flex gap-2">
                <x-button>Save</x-button>
                <a href="/register/lots/{{ $lot->id }}" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-3 py-1.5 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light">Cancel</a>
            </div>
        </form>
    </x-card>

    <x-card class="mt-6 max-w-2xl">
        <x-section-heading>Withdraw this lot</x-section-heading>
        @if ($blockers !== [])
            <p class="mb-1 text-sm text-bend-soft">Only a lot added by mistake is withdrawn, and only once nothing hangs off it:</p>
            <ul class="list-disc pl-5 text-sm text-bend-soft">@foreach ($blockers as $blocker)<li>{{ $blocker }}</li>@endforeach</ul>
        @else
            <p class="mb-2 text-sm text-bend-soft">For a lot added by mistake. Its households go with it. Nothing is deleted: it is kept, marked withdrawn, with your reason.</p>
            @include('register::partials.withdraw', ['action' => "/register/lots/{$lot->id}/withdraw", 'what' => 'lot '.$lot->lot_no])
        @endif
    </x-card>
@endsection
