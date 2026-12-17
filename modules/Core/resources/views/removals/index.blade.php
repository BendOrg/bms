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
                    @php $person = $removal->contact; @endphp
                    <tr>
                        <td>#{{ $removal->id }}</td>
                        <td>@php($href = app(\Modules\Core\Pages\PersonPages::class)->contact($person->id))@if ($href)<a href="{{ $href }}">{{ $person->name }}</a>@else{{ $person->name }}@endif</td>
                        <td>{{ ucfirst($removal->status) }}@if ($removal->status === 'waiting' && $removal->roll_until) <span class="text-bend-soft">(roll kept until @date($removal->roll_until))</span>@endif</td>
                        <td>{{ \Modules\Core\Models\RemovalRequest::HOW[$removal->asked_how] ?? $removal->asked_how }}, @date(\Modules\Core\Support\BendDate::local($removal->asked_at))</td>
                        <td>
                            @if ($removal->bills_settled_at && ! isset($needsStatement[$removal->id]))
                                @date(\Modules\Core\Support\BendDate::local($removal->bills_settled_at))
                            @elseif (isset($needsStatement[$removal->id]) && $canSettle)
                                @if ($removal->bills_settled_at)
                                    <p class="mb-1 text-bend-soft">Said on @date(\Modules\Core\Support\BendDate::local($removal->bills_settled_at)), before the last bill was closed: say it again.</p>
                                @endif
                                <form method="POST" action="{{ route('core.removals.bills-settled', $removal->id, false) }}" class="flex flex-wrap items-end gap-2">
                                    @csrf
                                    {{-- :error="null": Several forms on this page send this field, one for each row: a refused one's error shows at the top of the page, not in every row (#215). --}}
                                    <x-field name="bills_note" personal-note required maxlength="500" label="Where were the bills settled?" aria-label="Where were the bills settled? Request {{ $removal->id }}" :error="null" :old="false" />
                                    <x-button size="sm">All bills settled</x-button>
                                </form>
                            @else
                                <span class="text-bend-soft">{{ isset($needsStatement[$removal->id]) ? 'Waiting for the bills statement' : ($removal->status === 'waiting' ? 'No bills' : 'Not yet') }}</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
        <div class="mt-4">{{ $pages->links() }}</div>
    @endif
@endsection
