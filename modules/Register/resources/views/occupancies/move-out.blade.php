@extends('layouts.app')
@section('title', $occupancy->person->name().' is moving out')
@section('content')
    <p class="text-sm text-bend-soft"><a href="/register/lots/{{ $occupancy->household->lot_id }}" class="text-bend-teal underline">Lot {{ $occupancy->household->lot->lot_no }}</a> › Moving out</p>
    <x-page-heading>{{ $occupancy->person->name() }} is moving out</x-page-heading>

    @if ($errors->any())
        <x-flash warn>
            <ul class="list-disc pl-5">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
        </x-flash>
    @endif

    <x-card tone="amber" class="max-w-2xl">
        <form method="POST" action="/register/occupancies/{{ $occupancy->id }}/move-out" class="flex flex-col gap-4">
            @csrf
            <p class="text-sm">{{ $occupancy->person->name() }} has lived in {{ $occupancy->household->label }} since {{ $occupancy->moved_in->format('j M Y') }}.</p>
            <x-input label="Moving-out date" type="date" name="moved_out" required :value="old('moved_out', $today)" min="{{ $occupancy->moved_in->toDateString() }}" max="{{ $today }}" />
            @if ($needsFinalAccount)
                <x-input label="Note for the final account (optional)" type="textarea" name="notes" rows="2" maxlength="1000" full>{{ old('notes') }}</x-input>
                <p class="text-sm text-bend-soft">They stay on the records as a former resident. The finance team gets a final account to do.</p>
            @else
                <p class="text-sm text-bend-soft">They stay on the records as a former resident. A short stay needs no final account.</p>
            @endif
            <div class="flex gap-2">
                <x-button>Save</x-button>
                <a href="/register/lots/{{ $occupancy->household->lot_id }}" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-3 py-1.5 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light">Cancel</a>
            </div>
        </form>
    </x-card>
@endsection
