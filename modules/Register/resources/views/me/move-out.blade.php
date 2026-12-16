@extends('layouts.app')
@section('title', 'I have moved out')
@section('content')
    <x-breadcrumb :trail="[['Lot '.$lot->lot_no, route('register.lots.show', $lot->id, false)]]">Moving out</x-breadcrumb>
    <x-page-heading>I have moved out</x-page-heading>

    <x-flash-messages />

    <x-card tone="amber" class="max-w-2xl">
        <form method="POST" action="{{ route('register.me.move-out.store', $occupancy->id, false) }}" class="flex flex-col gap-4">
            @csrf
            <p class="text-sm">You have lived in {{ $occupancy->household->label }} since @date($occupancy->moved_in).</p>
            <x-field label="The day I moved out" type="date" name="moved_out" required :value="$today" min="{{ $occupancy->moved_in->toDateString() }}" max="{{ $today }}" :error="null" />
            <x-field label="Note for the final account (optional)" type="textarea" name="notes" personal-note rows="2" maxlength="1000" full :error="null"></x-field>
            <x-help>You stay on the records as a former resident. A final account goes on the list of final accounts to do, and whoever keeps the register is told.</x-help>
            <x-form-actions>
                <x-button>Save</x-button>
                <x-button :href="route('register.lots.show', $lot->id, false)" variant="secondary">Cancel</x-button>
            </x-form-actions>
        </form>
    </x-card>
@endsection
