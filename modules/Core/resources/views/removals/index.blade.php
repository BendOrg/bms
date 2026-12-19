@extends('layouts.app')
@section('title', 'Removals')
@section('content')
    <x-page-heading>Removals</x-page-heading>
    <x-help class="mb-4">Requests to remove a person's data. Open the person's page to prepare or confirm a request. Once a person is removed, only the number is shown.</x-help>

    @if ($requests->isEmpty())
        <x-empty>No one has asked yet.</x-empty>
    @else
        <x-table label="Removal requests">
            <thead><tr><th>Request</th><th>Person</th><th>State</th><th>Asked</th><th>Bills settled</th></tr></thead>
            <tbody>
                @foreach ($requests as $removal)
                    <tr>
                        <td>#{{ $removal->id }}</td>
                        <td>@if ($personPages[$removal->contact_id])<a href="{{ $personPages[$removal->contact_id] }}">{{ $removal->contact->name }}</a>@else{{ $removal->contact->name }}@endif</td>
                        <td>{{ ucfirst($removal->status) }}@if ($removal->status === 'waiting' && $removal->roll_until) <span class="text-muted">(roll kept until @date($removal->roll_until))</span>@endif</td>
                        <td>{{ $removal->howLabel() }}, @localDate($removal->asked_at)</td>
                        <td>
                            @if ($removal->bills_settled_at && ! isset($needsStatement[$removal->id]))
                                @localDate($removal->bills_settled_at)
                            @elseif (isset($needsStatement[$removal->id]) && $canSettle)
                                @if ($removal->bills_settled_at)
                                    <p class="mb-1 text-muted">Said on @localDate($removal->bills_settled_at), before the last bill was closed: say it again.</p>
                                @endif
                                <x-dialog id="bills-settled-{{ $removal->id }}" title="All bills settled for request #{{ $removal->id }}" trigger="All bills settled" button>
                                    <form method="POST" action="{{ route('core.removals.bills-settled', $removal->id, false) }}" class="flex flex-col gap-3">
                                        @csrf
                                        <input type="hidden" name="dialog" value="bills-settled-{{ $removal->id }}">
                                        <x-field name="bills_note" personal-note required maxlength="500" label="Where were the bills settled?" full :returned="old('dialog') === 'bills-settled-'.$removal->id" />
                                        <x-form-actions>
                                            <x-button size="sm">All bills settled</x-button>
                                            <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                                        </x-form-actions>
                                    </form>
                                </x-dialog>
                            @else
                                <span class="text-muted">{{ isset($needsStatement[$removal->id]) ? 'Waiting for the bills statement' : ($removal->status === 'waiting' ? 'No bills' : 'Not yet') }}</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
        <div class="mt-4">{{ $pages->links() }}</div>
    @endif
@endsection
