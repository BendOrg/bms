{{-- The state of a contact's two-step log-in, with the reset form for a system admin. Needs $contact, and
     $resetAction, the address the page that includes it takes the reset at (#131);
     TwoStepComposer adds $twoStep, $reasons, $required and $mayReset. --}}
<div class="flex flex-col gap-1">
    @if ($twoStep === null)
        <p>Two-step log-in: not set up</p>
    @else
        <p>Two-step log-in: on since @dateLong(\Modules\Core\Support\BendDate::local($twoStep->confirmed_at)), {{ $twoStep->codesLeft() }} recovery codes left</p>
    @endif
    @if ($reasons !== [])
        <p class="text-bend-soft">Required because of: {{ collect($reasons)->map(fn ($r) => $r->label)->implode(', ') }}</p>
    @elseif ($required)
        <p class="text-bend-soft">Required: system admin</p>
    @endif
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
