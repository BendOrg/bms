@extends('layouts.app')
@section('title', 'Changes by owners and residents')
@section('content')
    <x-page-heading>Changes by owners and residents</x-page-heading>
    <x-help class="mb-4">What owners and residents have recorded themselves. Look each one over and press Checked. A stay someone recorded for themselves opens no lot page until it is confirmed. The lot's owner is asked to confirm it; you can do it too. If it is wrong, withdraw it on the lot page instead.</x-help>

    @if ($pastEnd->isNotEmpty())
        <x-section-heading id="past-end-heading">Stays past their expected end</x-section-heading>
        <x-help class="mb-2 max-w-3xl">No owner of these lots can log in to settle them. Open the lot: move the person out if they have left, or change the expected end if they are staying longer. Until then BMS counts the stay as over.</x-help>
        <x-table class="mb-6" labelledby="past-end-heading">
            <thead><tr><th>Lot</th><th>Person</th><th>Role</th><th>Expected end</th></tr></thead>
            <tbody>
                @foreach ($pastEnd as $stay)
                    <tr>
                        <td><a href="{{ route('register.lots.show', $stay->household->lot_id, false) }}#stay-{{ $stay->id }}">Lot {{ $stay->household->lot->lot_no }}</a></td>
                        <td>{{ $stay->contact->name }}</td>
                        <td>{{ $stay->roleLabel() }}</td>
                        <td>@date($stay->expected_until)</td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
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
                        <td>{{ $change->kindLabel() }}</td>
                        <td>{{ $change->person?->name }}@if ($change->household) Household {{ $change->household->label }}@endif</td>
                        <td>{{ $change->occupancy?->roleLabel() ?? '' }}</td>
                        <td>
                            @if (in_array($change->id, $selfRecorded, true))
                                <x-help as="span">Another officer checks this</x-help>
                            @else
                                <form method="POST" action="{{ route('register.owner-changes.checked', $change->id, false) }}">
                                    @csrf
                                    <x-button size="sm" variant="secondary">{{ $change->confirmsStay() && $change->occupancy?->withdrawn_at === null ? 'Confirm the stay' : 'Checked' }}</x-button>
                                </form>
                                @if (in_array($change->id, $ownerAsked, true))<x-help as="span">The owner has been asked</x-help>@endif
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
                        <td>{{ $change->kindLabel() }}</td>
                        <td>{{ $change->person?->name }}@if ($change->household) Household {{ $change->household->label }}@endif</td>
                        <td>{{ $change->occupancy?->roleLabel() ?? '' }}</td>
                        <td>Checked by {{ $change->checker?->name }} on @datetime($change->checked_at)</td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
    @endif
@endsection
