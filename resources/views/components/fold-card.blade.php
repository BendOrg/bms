{{-- A card that starts folded: the summary line (a name, a date, a badge) shows; a click rolls down the rest.
     With `muted`, the card is for something past and reads quieter. --}}
@props(['muted' => false])
<details {{ $attributes->class(['group/fold rounded-lg border border-bend-line bg-white', 'opacity-80' => $muted]) }}>
    <summary class="flex cursor-pointer list-none flex-wrap items-center gap-x-3 gap-y-1 rounded-lg px-4 py-2.5 hover:bg-bend-teal-light/50 focus-visible:outline-2 focus-visible:outline-bend-teal [&::-webkit-details-marker]:hidden">
        {{ $summary }}
        <svg class="ml-auto size-4 flex-none text-bend-soft transition-transform group-open/fold:rotate-180 print:hidden" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 011.06.02L10 11.06l3.71-3.83a.75.75 0 111.08 1.04l-4.25 4.39a.75.75 0 01-1.08 0L5.21 8.27a.75.75 0 01.02-1.06z" clip-rule="evenodd"/></svg>
    </summary>
    <div class="border-t border-bend-line px-4 py-3">
        {{ $slot }}
    </div>
</details>
