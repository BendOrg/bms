{{-- The state of a contact's two-step log-in, with the reset form for a system admin. Needs $contact. --}}
@php
    $twoStep = \Modules\Core\Models\TwoStepLogin::currentFor($contact);
    $rule = app(\Modules\Core\TwoStep\TwoStepRule::class);
    $reasons = $rule->reasons($contact);
@endphp
<div class="flex flex-col gap-1">
    @if ($twoStep === null)
        <p>Two-step log-in: not set up</p>
    @else
        <p>Two-step log-in: on since @dateLong($twoStep->confirmed_at->timezone('Australia/Sydney')), {{ $twoStep->codesLeft() }} recovery codes left</p>
    @endif
    @if ($reasons !== [])
        <p class="text-bend-soft">Required because of: {{ collect($reasons)->map(fn ($r) => $r->label)->implode(', ') }}</p>
    @elseif ($rule->needs($contact))
        <p class="text-bend-soft">Required: system admin</p>
    @endif
    @if ($twoStep !== null && auth()->user()->isSystemAdmin() && ! $contact->is(auth()->user()))
        <form method="POST" action="{{ route('register.contacts.two-step.reset', $contact, false) }}" class="flex items-end gap-1" hx-post="{{ route('register.contacts.two-step.reset', $contact, false) }}" hx-target="#login-{{ $contact->id }}" hx-swap="outerHTML"
            hx-confirm="Reset {{ $contact->name }}'s two-step log-in? They must set it up again." hx-disabled-elt="find button">
            @csrf
            <x-field name="reason" personal-note required maxlength="200" label="Reason" aria-label="Reason for resetting {{ $contact->name }}'s two-step log-in" :error="null" :old="false" />
            <x-button variant="secondary" size="sm">Reset two-step log-in</x-button>
        </form>
    @endif
</div>
