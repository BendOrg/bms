{{-- Number plus label. Without a tone the tiles cycle orange, teal, amber by position among siblings. --}}
@props(['label' => '', 'href' => null, 'tone' => null, 'warn' => false])
@php
    if ($warn) {
        $classes = 'border-t-bend-amber bg-bend-butter/60 [&_b]:text-bend-amber-ink';
    } elseif ($tone !== null) {
        $classes = \App\View\Tone::tile($tone);
    } else {
        $classes = \App\View\Tone::tile('orange')
            .' [&:nth-child(3n+2)]:border-t-bend-teal [&:nth-child(3n+2)]:from-bend-teal-light [&:nth-child(3n+2)_b]:text-bend-teal'
            .' [&:nth-child(3n)]:border-t-bend-amber [&:nth-child(3n)]:from-bend-amber-light [&:nth-child(3n)_b]:text-bend-amber-ink';
    }
    $base = 'block min-w-36 rounded-xl border border-t-5 border-border/70 px-4 py-3 text-bend-ink no-underline shadow-sm';
@endphp
@if ($href)
    <a href="{{ $href }}" {{ $attributes->class([$base, $classes, 'hover:shadow-md']) }}><b class="block text-2xl font-bold tabular-nums">{{ $slot }}</b><span class="text-sm text-muted">{{ $label }}</span></a>
@else
    <div {{ $attributes->class([$base, $classes]) }}><b class="block text-2xl font-bold tabular-nums">{{ $slot }}</b><span class="text-sm text-muted">{{ $label }}</span></div>
@endif
