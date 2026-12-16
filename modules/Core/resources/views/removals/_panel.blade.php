{{-- The removal section of a contact's page, for whoever may act on removals (#76). --}}
@php
    $request = $panel['request'];
    $labels = ['asked' => 'Asked, waiting to be prepared', 'prepared' => 'Prepared, waiting for a different officer to confirm', 'waiting' => 'Confirmed, waiting for the bills or the roll keeping period'];
@endphp
<x-collapsible-section tone="orange" id="removal" :summary="$request ? 'Request #'.$request->id.': '.$request->status : null" :open="$errors->has('removal') || $errors->has('reason')">
<x-slot:heading>Remove this person's data</x-slot:heading>
<x-card tone="orange">
    <div class="flex flex-col gap-3 text-sm">
        <p>BMS wipes the log-in, phones, notes and files at once. The name, email, address and address for service go when the bills are settled and the roll keeping period has passed; the roll data itself stays until then.
            @unless ($panel['waits'])They were never on the roll and had no bills, so confirming removes everything at once.@endunless</p>

        @if ($panel['blockers'] !== [])
            <div>
                <p class="font-semibold">What stops it now</p>
                <ul class="list-disc pl-5">
                    @foreach ($panel['blockers'] as $blocker)
                        <li>{{ $blocker->message }}. <span class="text-bend-soft">Way through: {{ $blocker->wayThrough }}</span>@if ($blocker->link) <a href="{{ $blocker->link }}">Open</a>@endif</li>
                    @endforeach
                </ul>
            </div>
        @else
            <p class="text-bend-soft">Nothing stops a removal now.</p>
        @endif

        @if ($request)
            <p><b>Request #{{ $request->id }}:</b> {{ $labels[$request->status] ?? $request->status }}. How asked: {{ \Modules\Core\Models\RemovalRequest::HOW[$request->asked_how] ?? $request->asked_how }}, @date($request->asked_at->timezone(config('app.timezone'))).</p>
            <div class="flex flex-wrap items-end gap-3">
                @if ($request->status === 'asked')
                    <form method="POST" action="{{ route('core.removals.prepare', $request->id, false) }}">@csrf<x-button>Prepare</x-button></form>
                @endif
                @if ($panel['canConfirm'])
                    <form method="POST" action="{{ route('core.removals.confirm', $request->id, false) }}">@csrf<x-button variant="danger">Confirm the removal</x-button></form>
                @elseif ($request->status === 'prepared')
                    <span class="text-bend-soft">You prepared this request, so a different officer confirms it.</span>
                @endif
                @if (in_array($request->status, ['asked', 'prepared'], true))
                    <form method="POST" action="{{ route('core.removals.withdraw', $request->id, false) }}" class="flex flex-wrap items-end gap-2">
                        @csrf
                        <x-field name="reason" personal-note label="Withdraw the request, saying why" required maxlength="200" :old="false" />
                        <x-button variant="secondary">Withdraw</x-button>
                    </form>
                @endif
            </div>
        @else
            <form method="POST" action="{{ route('core.removals.ask-for', $person->id, false) }}" class="flex flex-wrap items-end gap-2">
                @csrf
                <x-field type="select" label="How was it asked?" name="asked_how" :error="null">
                    <option value="email">By email</option>
                    <option value="paper">On paper</option>
                </x-field>
                <x-button>Record a request</x-button>
            </form>
        @endif
    </div>
</x-card>
</x-collapsible-section>
