{{-- One big figure on a card (#218): the label above, the figure below. `size="lg"` (default) is for the dashboards
     read across a room; `md` for an overview among other content. For a smaller figure that may be a link, use <x-tile>.
     The large figure scales with the card's width (a container query), so a long one such as $18,662.50 still fits
     when five cards share a row (#415). --}}
@props(['label', 'tone' => 'teal', 'size' => 'lg'])
@php
    [$labelText, $figure] = [
        'lg' => ['text-lg', 'text-[clamp(1.5rem,15cqi,3.75rem)] leading-tight'],
        'md' => ['text-sm', 'text-[clamp(1.25rem,15cqi,1.875rem)] leading-tight'],
    ][$size] ?? throw new InvalidArgumentException("Unknown stat size '{$size}'");
@endphp
<x-card :tone="$tone" :attributes="$attributes->class(['@container min-w-0'])"><p class="{{ $labelText }} text-muted">{{ $label }}</p><p class="{{ $figure }} font-bold tabular-nums">{{ $slot }}</p></x-card>
