{{-- A card that starts folded: the summary line (a name, a date, a badge) shows; a click rolls down the rest.
     With `muted`, the card is for something past and reads quieter: a tinted surface, not faded text, which would be too faint (#438). --}}
@props(['muted' => false])
<details {{ $attributes->class(['group/fold rounded-lg border border-border', $muted ? 'bg-surface-muted' : 'bg-surface']) }}>
    <summary class="flex cursor-pointer list-none flex-wrap items-center gap-x-3 gap-y-1 rounded-lg px-4 py-2.5 hover:bg-bend-teal-light/50 focus-visible:outline-2 focus-visible:outline-focus [&::-webkit-details-marker]:hidden">
        {{ $summary }}
        <x-icon name="chevron-down" class="ml-auto size-4 flex-none text-muted transition-transform group-open/fold:rotate-180 print:hidden" />
    </summary>
    <div class="border-t border-divider px-4 py-3">
        {{ $slot }}
    </div>
</details>
