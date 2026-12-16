@extends('layouts.app')
@section('title', 'Changes by owners and residents')
@section('content')
    <x-page-heading>Changes by owners and residents</x-page-heading>
    <p class="mb-4 text-sm text-bend-soft">What owners and residents have recorded themselves. Look each one over and press Checked.</p>
    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif

    <x-section-heading>To check</x-section-heading>
    @if ($unchecked->isEmpty())
        <p class="mb-6 text-sm text-bend-soft">Nothing to check.</p>
    @else
        <x-table class="mb-6">
            <thead><tr><th>When</th><th>Lot</th><th>Who</th><th>What</th><th>Person</th><th>Role</th><th></th></tr></thead>
            <tbody>
                @foreach ($unchecked as $change)
                    <tr>
                        <td>@datetime($change->created_at)</td>
                        <td><a href="{{ route('register.lots.show', $change->lot_id, false) }}">Lot {{ $change->lot->lot_no }}</a></td>
                        <td>{{ $change->owner->name }}</td>
                        <td>{{ \Modules\Register\Models\OwnerChange::KINDS[$change->kind] ?? $change->kind }}</td>
                        <td>{{ $change->person?->name }}@if ($change->household) Household {{ $change->household->label }}@endif</td>
                        <td>{{ \Modules\Register\Models\Occupancy::ROLES[$change->occupancy?->role] ?? '' }}</td>
                        <td>
                            @if ((int) $change->owner_contact_id === (int) auth()->id())
                                <span class="text-sm text-bend-soft">Another officer checks this</span>
                            @else
                                <form method="POST" action="{{ route('register.owner-changes.checked', $change->id, false) }}">
                                    @csrf
                                    <x-button size="sm" variant="secondary">Checked</x-button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
    @endif

    <x-section-heading>Checked, most recent 100</x-section-heading>
    @if ($checked->isEmpty())
        <p class="text-sm text-bend-soft">None yet.</p>
    @else
        <x-table>
            <thead><tr><th>When</th><th>Lot</th><th>Who</th><th>What</th><th>Person</th><th>Role</th><th>Checked</th></tr></thead>
            <tbody>
                @foreach ($checked as $change)
                    <tr>
                        <td>@datetime($change->created_at)</td>
                        <td><a href="{{ route('register.lots.show', $change->lot_id, false) }}">Lot {{ $change->lot->lot_no }}</a></td>
                        <td>{{ $change->owner->name }}</td>
                        <td>{{ \Modules\Register\Models\OwnerChange::KINDS[$change->kind] ?? $change->kind }}</td>
                        <td>{{ $change->person?->name }}@if ($change->household) Household {{ $change->household->label }}@endif</td>
                        <td>{{ \Modules\Register\Models\Occupancy::ROLES[$change->occupancy?->role] ?? '' }}</td>
                        <td>Checked by {{ $change->checker?->name }} on @datetime($change->checked_at)</td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
    @endif
@endsection
