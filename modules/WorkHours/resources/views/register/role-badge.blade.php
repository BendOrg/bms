{{-- Slot register.lot.resident.role: the (i) beside a current resident's role, and whether the role owes work hours. --}}
<span class="ml-0.5 inline-flex size-5 cursor-help items-center justify-center rounded-full bg-bend-teal-light text-xs font-semibold italic text-bend-teal-dark" tabindex="0" role="img" title="{{ $help }}" aria-label="{{ $help }}">i</span>
@unless ($owes)
    <span class="text-sm text-bend-soft">(no work hours)</span>
@endunless
