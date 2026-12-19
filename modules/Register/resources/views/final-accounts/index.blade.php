@extends('layouts.app')
@section('title', 'Final accounts')
@section('content')
    <x-breadcrumb :trail="[['Residents', route('register.overview', [], false)]]">Final accounts</x-breadcrumb>
    <x-page-heading>Final accounts</x-page-heading>


    <x-help class="mb-4">When someone moves out, their final account is checked: levies, electricity to the moving-out date, and any unworked hours.</x-help>

    <x-section-heading tone="orange" id="to-do-heading">To do ({{ $open->count() }})</x-section-heading>
    <x-table class="mb-6" labelledby="to-do-heading">
        <thead><tr><th>Who</th><th>Household</th><th>Bills to</th><th>Moved out</th><th>Raised on</th><th>Mark done</th></tr></thead>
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
                    {{-- Who received the household's bills when the account was raised (#191), never today's tick. --}}
                    <td>@if ($account->recipient){{ $account->recipient->name }}@else<span class="text-muted">not recorded</span>@endif</td>
                    <td>@date($account->occupancy->moved_out)</td>
                    <td>@date($account->raised_on)@if ($account->notes)<br><span class="whitespace-pre-line text-muted">{{ $account->notes }}</span>@endif</td>
                    <td>
                        @if ($canMark)
                            <x-dialog id="final-account-{{ $account->id }}" title="Final account done: {{ $account->occupancy->contact->name }}" trigger="Done" button>
                                <form method="POST" action="{{ route('register.final-accounts.done', $account->id, false) }}" class="flex flex-col gap-3">
                                    @csrf
                                    @method('PATCH')
                                    <input type="hidden" name="dialog" value="final-account-{{ $account->id }}">
                                    <x-field name="notes" personal-note maxlength="1000" label="Note" optional full :returned="old('dialog') === 'final-account-'.$account->id" />
                                    <x-form-actions>
                                        <x-button size="sm">Done</x-button>
                                        <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                                    </x-form-actions>
                                </form>
                            </x-dialog>
                        @endif
                    </td>
                </tr>
            @empty
                <x-empty colspan="6">Nothing to do.</x-empty>
            @endforelse
        </tbody>
    </x-table>

    <x-section-heading tone="leaf" id="done-heading">Done ({{ $done->count() }})</x-section-heading>
    <x-table labelledby="done-heading">
        <thead><tr><th>Who</th><th>Household</th><th>Bills to</th><th>Moved out</th><th>Done</th><th>Note</th></tr></thead>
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
                    {{-- Who received the household's bills when the account was raised (#191), never today's tick. --}}
                    <td>@if ($account->recipient){{ $account->recipient->name }}@else<span class="text-muted">not recorded</span>@endif</td>
                    <td>@date($account->occupancy->moved_out)</td>
                    <td>@date($account->done_on)@if ($account->done_by && isset($doers[$account->done_by])) by {{ $doers[$account->done_by]->name }}@endif</td>
                    <td class="whitespace-pre-line">{{ $account->notes }}</td>
                </tr>
            @empty
                <x-empty colspan="6">None yet.</x-empty>
            @endforelse
        </tbody>
    </x-table>
@endsection
