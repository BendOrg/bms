{{-- The removal section of a contact's page, for whoever may act on removals (#76). --}}
@php($request = $panel['request'])
<x-collapsible-section tone="orange" id="removal" :summary="$request ? 'Request #'.$request->id.': '.$request->status : null" :open="$errors->has('removal') || $errors->has('reason')">
<x-slot:heading>Remove this person's data</x-slot:heading>
<x-card tone="orange">
    @unless ($request)
        <div class="mb-3 flex flex-wrap gap-2">
            <x-dialog id="record-removal-request" title="Record a request" trigger="Record a request" button>
                <form method="POST" action="{{ route('core.removals.ask-for', $person->id, false) }}" class="flex flex-col gap-3">
                    @csrf
                    <input type="hidden" name="dialog" value="record-removal-request">
                    <x-field type="select" label="How was it asked?" name="asked_how" required full :returned="old('dialog') === 'record-removal-request'">
                        <option value="email" @selected(old('dialog') === 'record-removal-request' && old('asked_how') === 'email')>By email</option>
                        <option value="paper" @selected(old('dialog') === 'record-removal-request' && old('asked_how') === 'paper')>On paper</option>
                    </x-field>
                    <x-form-actions>
                        <x-button size="sm">Record a request</x-button>
                        <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                    </x-form-actions>
                </form>
            </x-dialog>
        </div>
    @endunless
    <div class="flex flex-col gap-3 text-sm">
        <p>BMS wipes the log-in, phones, notes and files at once. The name, email, address and address for service go when the bills are settled and the roll keeping period has passed; the roll data itself stays until then.
            @unless ($panel['waits'])They were never on the roll and had no bills, so confirming removes everything at once.@endunless</p>

        @if ($panel['blockers'] !== [])
            <div>
                <p class="font-semibold">What stops it now</p>
                <ul class="list-disc pl-5">
                    @foreach ($panel['blockers'] as $blocker)
                        <li>{{ $blocker->message }}. <span class="text-muted">Way through: {{ $blocker->wayThrough }}</span>@if ($blocker->link) <a href="{{ $blocker->link }}">Open</a>@endif</li>
                    @endforeach
                </ul>
            </div>
        @else
            <x-empty size="base">Nothing stops a removal now.</x-empty>
        @endif

        @if ($request)
            <p><b>Request #{{ $request->id }}:</b> {{ $request->statusLabel() }}. How asked: {{ $request->howLabel() }}, @localDate($request->asked_at).</p>
            <x-form-row>
                @if ($request->status === 'asked')
                    <form method="POST" action="{{ route('core.removals.prepare', $request->id, false) }}">@csrf<x-button>Prepare</x-button></form>
                @endif
                @if ($panel['canConfirm'])
                    <form method="POST" action="{{ route('core.removals.confirm', $request->id, false) }}">@csrf<x-button variant="danger">Confirm the removal</x-button></form>
                @elseif ($request->status === 'prepared')
                    <span class="text-muted">You prepared this request, so a different officer confirms it.</span>
                @endif
                @if (in_array($request->status, ['asked', 'prepared'], true))
                    <x-dialog id="withdraw-removal-request" title="Withdraw the request" trigger="Withdraw" button>
                        <form method="POST" action="{{ route('core.removals.withdraw', $request->id, false) }}" class="flex flex-col gap-3">
                            @csrf
                            <input type="hidden" name="dialog" value="withdraw-removal-request">
                            <x-field name="reason" personal-note label="Withdraw the request, saying why" required maxlength="200" full :old="false" :returned="old('dialog') === 'withdraw-removal-request'" />
                            <x-form-actions>
                                <x-button variant="danger" size="sm">Withdraw</x-button>
                                <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                            </x-form-actions>
                        </form>
                    </x-dialog>
                @endif
            </x-form-row>
        @endif
    </div>
</x-card>
</x-collapsible-section>
