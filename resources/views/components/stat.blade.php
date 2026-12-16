{{-- One big figure on a card (#218): the label above, the figure below. `size="lg"` (default) is for the dashboards
     read across a room; `md` for an overview among other content. For a smaller figure that may be a link, use <x-tile>. --}}
@props(['label', 'tone' => 'teal', 'size' => 'lg'])
@php
    [$labelText, $figure] = [
        'lg' => ['text-lg', 'text-4xl sm:text-5xl lg:text-6xl'],
        'md' => ['text-sm', 'text-3xl'],
    ][$size] ?? throw new InvalidArgumentException("Unknown stat size '{$size}'");
@endphp
<x-card :tone="$tone" :attributes="$attributes->class(['min-w-0'])"><p class="{{ $labelText }} text-muted">{{ $label }}</p><p class="{{ $figure }} font-bold tabular-nums">{{ $slot }}</p></x-card>
