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
            @module('workhours')
                <input type="hidden" name="does_work_hours" value="0">
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="does_work_hours" value="1" @checked(old('does_work_hours', $household->does_work_hours))> Does work hours</label>
            @endmodule
            <div class="flex gap-2">
                <x-button>Save</x-button>
                <a href="/register/lots/{{ $household->lot_id }}" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-3 py-1.5 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light">Cancel</a>
            </div>
        </form>
    </x-card>
@endsection
