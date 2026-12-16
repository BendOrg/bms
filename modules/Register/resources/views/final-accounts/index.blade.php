@extends('layouts.app')
@section('title', 'Final accounts')
@section('content')
    <p class="text-sm text-bend-soft"><a href="{{ route('register.overview', [], false) }}">Residents</a> › Final accounts</p>
    <x-page-heading>Final accounts</x-page-heading>

    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif

    <p class="mb-4 text-sm text-bend-soft">When someone moves out, their final account is checked: levies, electricity to the moving-out date, and any unworked hours.</p>

    <x-section-heading tone="orange">To do ({{ $open->count() }})</x-section-heading>
    <x-table class="mb-6">
        <thead><tr><th>Who</th><th>Household</th><th>Moved out</th><th>Raised on</th><th>Mark done</th></tr></thead>
        <tbody>
            @forelse ($open as $account)
                <tr>
                    <td>
                        @if ($account->occupancy->contact->withdrawn_at === null)
                            <a href="{{ route('register.contacts.show', $account->occupancy->contact_id, false) }}">{{ $account->occupancy->contact->name }}</a>
                        @else
                            {{ $account->occupancy->contact->name }}
                        @endif
                    </td>
                    <td>Lot {{ $account->occupancy->household->lot->lot_no }}, {{ $account->occupancy->household->label }}</td>
                    <td>@date($account->occupancy->moved_out)</td>
                    <td>@date($account->raised_on)@if ($account->notes)<br><span class="whitespace-pre-line text-bend-soft">{{ $account->notes }}</span>@endif</td>
                    <td>
                        @if ($canMark)
                            <form method="POST" action="{{ route('register.final-accounts.done', $account->id, false) }}" class="flex flex-wrap items-end gap-2">
                                @csrf
                                @method('PATCH')
                                <x-field name="notes" personal-note maxlength="1000" label="Note" optional :error="null" :old="false" />
                                <x-button size="sm">Done</x-button>
                            </form>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="5" class="text-bend-soft">Nothing to do.</td></tr>
            @endforelse
        </tbody>
    </x-table>

    <x-section-heading tone="leaf">Done ({{ $done->count() }})</x-section-heading>
    <x-table>
        <thead><tr><th>Who</th><th>Household</th><th>Moved out</th><th>Done</th><th>Note</th></tr></thead>
        <tbody>
            @forelse ($done as $account)
                <tr>
                    <td>
                        @if ($account->occupancy->contact->withdrawn_at === null)
                            <a href="{{ route('register.contacts.show', $account->occupancy->contact_id, false) }}">{{ $account->occupancy->contact->name }}</a>
                        @else
                            {{ $account->occupancy->contact->name }}
                        @endif
                    </td>
                    <td>Lot {{ $account->occupancy->household->lot->lot_no }}, {{ $account->occupancy->household->label }}</td>
                    <td>@date($account->occupancy->moved_out)</td>
                    <td>@date($account->done_on)@if ($account->done_by && isset($doers[$account->done_by])) by {{ $doers[$account->done_by]->name }}@endif</td>
                    <td class="whitespace-pre-line">{{ $account->notes }}</td>
                </tr>
            @empty
                <tr><td colspan="5" class="text-bend-soft">None yet.</td></tr>
            @endforelse
        </tbody>
    </x-table>
@endsection
