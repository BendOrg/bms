{{-- The state of a contact's two-step log-in, with the reset form for a system admin. Needs $contact, and
     $resetAction, the address the page that includes it takes the reset at (#131);
     TwoStepComposer adds $twoStep, $required and $mayReset. A required one is flagged with a badge, not the
     abilities that require it (#391): those are on the access group's page. --}}
<div class="flex flex-col gap-1">
    <p>
        @if ($twoStep === null)
            Two-step log-in: not set up
        @else
            Two-step log-in: on since @localDateLong($twoStep->confirmed_at), {{ $twoStep->codesLeft() }} recovery codes left
        @endif
        @if ($required)
            <x-badge :kind="$twoStep === null ? 'warn' : 'signed'">Required</x-badge>
        @endif
    </p>
    @if ($mayReset)
        <form method="POST" action="{{ $resetAction }}" class="flex items-end gap-1" hx-post="{{ $resetAction }}" hx-target="#login-{{ $contact->id }}" hx-swap="outerHTML"
            hx-confirm="Reset {{ $contact->name }}'s two-step log-in? They must set it up again." hx-disabled-elt="find button">
            @csrf
            {{-- :error="null": Several forms on the contact page send `reason`: a refused one's error shows at the top of the page (#215). --}}
            <x-field name="reason" personal-note required maxlength="200" label="Reason" aria-label="Reason for resetting {{ $contact->name }}'s two-step log-in" :error="null" :old="false" />
            <x-button variant="secondary" size="sm">Reset two-step log-in</x-button>
        </form>
    @endif
</div>
