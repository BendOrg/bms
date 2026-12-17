{{-- Slot register.lot.resident.role: the (i) beside a current resident's role, and whether the role owes work hours.
     The (i) opens the help below it on a click, a tap or Enter (#229): a title tooltip shows neither on a touch screen nor on keyboard focus.
     It comes after the "no work hours" note, so the open help does not push that aside. It is help on screen, so it is left out of print. --}}
@unless ($owes)
    <span class="text-sm text-muted">(no work hours)</span>
@endunless
<details data-print-closed class="group/help inline-block align-middle print:hidden">
    <summary class="ml-0.5 inline-flex size-5 cursor-pointer list-none items-center justify-center rounded-full bg-info-surface align-middle text-xs font-semibold italic text-info-ink hover:bg-link hover:text-white focus-visible:outline-2 focus-visible:outline-focus pointer-coarse:size-8 group-open/help:bg-link group-open/help:text-white [&::-webkit-details-marker]:hidden" aria-label="What this role means">i</summary>
    <span class="mt-1 block max-w-md rounded-lg bg-info-surface px-2 py-1 text-sm text-info-ink">{{ $help }}</span>
</details>
