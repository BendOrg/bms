@extends('layouts.app')
@section('title', 'Changes by owners and residents')
@section('content')
    <x-page-heading>Changes by owners and residents</x-page-heading>
    <x-help class="mb-4">What owners and residents have recorded themselves. Look each one over and press Checked. A stay someone recorded for themselves opens no lot page until it is confirmed; if it is wrong, withdraw it on the lot page instead.</x-help>
    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif

    <x-section-heading id="to-check-heading">To check</x-section-heading>
    @if ($unchecked->isEmpty())
        <x-empty class="mb-6">Nothing to check.</x-empty>
    @else
        <x-table class="mb-6" labelledby="to-check-heading">
            <thead><tr><th>When</th><th>Lot</th><th>Who</th><th>What</th><th>Person</th><th>Role</th><th></th></tr></thead>
            <tbody>
                @foreach ($unchecked as $change)
                    <tr>
                        <td>@datetime($change->created_at)</td>
                        <td><a href="{{ route('register.lots.show', $change->lot_id, false) }}">Lot {{ $change->lot->lot_no }}</a></td>
                        <td>{{ $change->owner->name }}</td>
                        <td>{{ \Modules\Register\Models\OwnerChange::KINDS[$change->kind] ?? $change->kind }}</td>
                        <td>{{ $change->person?->name }}@if ($change->household) Household {{ $change->household->label }}@endif</td>
                        <td>{{ $change->occupancy?->roleLabel() ?? '' }}</td>
                        <td>
                            @if ((int) $change->owner_contact_id === (int) auth()->id())
                                <span class="text-sm text-bend-soft">Another officer checks this</span>
                            @else
                                <form method="POST" action="{{ route('register.owner-changes.checked', $change->id, false) }}">
                                    @csrf
                                    <x-button size="sm" variant="secondary">{{ $change->confirmsStay() && $change->occupancy?->withdrawn_at === null ? 'Confirm the stay' : 'Checked' }}</x-button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
    @endif

    <x-section-heading id="checked-heading">Checked, most recent 100</x-section-heading>
    @if ($checked->isEmpty())
        <x-empty>None yet.</x-empty>
    @else
        <x-table labelledby="checked-heading">
            <thead><tr><th>When</th><th>Lot</th><th>Who</th><th>What</th><th>Person</th><th>Role</th><th>Checked</th></tr></thead>
            <tbody>
                @foreach ($checked as $change)
                    <tr>
                        <td>@datetime($change->created_at)</td>
                        <td><a href="{{ route('register.lots.show', $change->lot_id, false) }}">Lot {{ $change->lot->lot_no }}</a></td>
                        <td>{{ $change->owner->name }}</td>
                        <td>{{ \Modules\Register\Models\OwnerChange::KINDS[$change->kind] ?? $change->kind }}</td>
                        <td>{{ $change->person?->name }}@if ($change->household) Household {{ $change->household->label }}@endif</td>
                        <td>{{ $change->occupancy?->roleLabel() ?? '' }}</td>
                        <td>Checked by {{ $change->checker?->name }} on @datetime($change->checked_at)</td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
    @endif
@endsection
