@extends('layouts.app')
@section('title', 'Removals')
@section('content')
    <x-page-heading>Removals</x-page-heading>
    <p class="mb-4 text-sm text-bend-soft">Requests to remove a person's data. Open the person's page to prepare or confirm a request. Once a person is removed, only the number is shown.</p>
    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif
    @if ($errors->any())
        <x-flash warn>
            <ul class="list-disc pl-5">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
        </x-flash>
    @endif

    @if ($requests->isEmpty())
        <p class="text-sm text-bend-soft">No one has asked yet.</p>
    @else
        <x-table>
            <thead><tr><th>Request</th><th>Person</th><th>State</th><th>Asked</th><th>Bills settled</th></tr></thead>
            <tbody>
                @foreach ($requests as $removal)
                    @php $person = $removal->contact; @endphp
                    <tr>
                        <td>#{{ $removal->id }}</td>
                        <td><a href="/contacts/{{ $person->id }}" class="text-bend-teal underline">{{ $person->name }}</a></td>
                        <td>{{ ucfirst($removal->status) }}@if ($removal->status === 'waiting' && $removal->roll_until) <span class="text-bend-soft">(roll kept until {{ $removal->roll_until->format('j M Y') }})</span>@endif</td>
                        <td>{{ \Modules\Core\Models\RemovalRequest::HOW[$removal->asked_how] ?? $removal->asked_how }}, {{ $removal->asked_at->timezone(config('app.timezone'))->format('j M Y') }}</td>
                        <td>
                            @if ($removal->bills_settled_at && ! isset($needsStatement[$removal->id]))
                                {{ $removal->bills_settled_at->timezone(config('app.timezone'))->format('j M Y') }}
                            @elseif (isset($needsStatement[$removal->id]) && $canSettle)
                                @if ($removal->bills_settled_at)
                                    <p class="mb-1 text-bend-soft">Said on {{ $removal->bills_settled_at->timezone(config('app.timezone'))->format('j M Y') }}, before the last bill was closed: say it again.</p>
                                @endif
                                <form method="POST" action="/removals/{{ $removal->id }}/bills-settled" class="flex flex-wrap items-end gap-2">
                                    @csrf
                                    <x-input name="bills_note" required maxlength="500" placeholder="Where were the bills settled?" aria-label="Where the bills of request {{ $removal->id }} were settled" />
                                    <x-button size="sm">All bills settled</x-button>
                                </form>
                            @else
                                <span class="text-bend-soft">{{ isset($needsStatement[$removal->id]) ? 'Waiting for the Finance Team' : ($removal->status === 'waiting' ? 'No bills' : 'Not yet') }}</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
    @endif
@endsection
