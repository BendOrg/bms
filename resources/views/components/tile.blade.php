{{-- Number plus label. Without a tone the tiles cycle orange, teal, amber by position among siblings. --}}
@props(['label' => '', 'href' => null, 'tone' => null, 'warn' => false])
@php
    $tones = [
        'orange' => 'border-t-bend-orange-bright bg-linear-to-b from-bend-orange-light to-white to-60% [&_b]:text-bend-ink',
        'teal' => 'border-t-bend-teal bg-linear-to-b from-bend-teal-light to-white to-60% [&_b]:text-bend-teal',
        'amber' => 'border-t-bend-amber bg-linear-to-b from-bend-amber-light to-white to-60% [&_b]:text-bend-amber-ink',
    ];
    if ($warn) {
        $classes = 'border-t-bend-amber bg-bend-butter/60 [&_b]:text-bend-amber-ink';
    } elseif ($tone !== null) {
        $classes = $tones[$tone] ?? throw new InvalidArgumentException("Unknown tile tone '{$tone}'");
    } else {
        $classes = $tones['orange']
            .' [&:nth-child(3n+2)]:border-t-bend-teal [&:nth-child(3n+2)]:from-bend-teal-light [&:nth-child(3n+2)_b]:text-bend-teal'
            .' [&:nth-child(3n)]:border-t-bend-amber [&:nth-child(3n)]:from-bend-amber-light [&:nth-child(3n)_b]:text-bend-amber-ink';
    }
    $base = 'block min-w-36 rounded-xl border border-t-[5px] border-gray-200/70 px-4 py-3 text-bend-ink no-underline shadow-sm';
@endphp
@if ($href)
    <a href="{{ $href }}" {{ $attributes->class([$base, $classes, 'hover:shadow-md']) }}><b class="block text-2xl font-bold tabular-nums">{{ $slot }}</b><span class="text-sm text-bend-soft">{{ $label }}</span></a>
@else
    <div {{ $attributes->class([$base, $classes]) }}><b class="block text-2xl font-bold tabular-nums">{{ $slot }}</b><span class="text-sm text-bend-soft">{{ $label }}</span></div>
@endif
