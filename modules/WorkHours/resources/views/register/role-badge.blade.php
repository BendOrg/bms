{{-- Slot register.lot.resident.role: the (i) beside a current resident's role, and whether the role owes work hours.
     The (i) opens the help below it on a click, a tap or Enter (#229): a title tooltip shows neither on a touch screen nor on keyboard focus.
     It comes after the "no work hours" note, so the open help does not push that aside. It is help on screen, so it is left out of print. --}}
@unless ($owes)
    <span class="text-sm text-bend-soft">(no work hours)</span>
@endunless
<details data-print-closed class="group/help inline-block align-middle print:hidden">
    <summary class="ml-0.5 inline-flex size-5 cursor-pointer list-none items-center justify-center rounded-full bg-bend-teal-light align-middle text-xs font-semibold italic text-bend-teal-dark hover:bg-bend-teal hover:text-white focus-visible:outline-2 focus-visible:outline-bend-teal pointer-coarse:size-8 group-open/help:bg-bend-teal group-open/help:text-white [&::-webkit-details-marker]:hidden" aria-label="What this role means">i</summary>
    <span class="mt-1 block max-w-md rounded-lg bg-bend-teal-light px-2 py-1 text-sm text-bend-teal-dark">{{ $help }}</span>
</details>
