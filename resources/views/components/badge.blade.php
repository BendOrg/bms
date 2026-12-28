@props(['kind' => 'muted'])
@php
    $styles = [
        'signed' => 'bg-info-surface text-info-ink',
        'warn' => 'bg-bend-butter text-bend-amber-ink',
        'muted' => 'bg-surface-muted text-muted',
    ][$kind] ?? throw new InvalidArgumentException("Unknown badge kind '{$kind}'");
@endphp
<span {{ $attributes->class(['inline-block rounded-full px-2 py-0.5 text-xs font-semibold', $styles]) }}>{{ $slot }}</span>
