@props(['tone' => 'teal', 'padding' => 'md'])
@php
    $top = \App\View\Tone::top($tone);
    $pad = [
        'md' => 'p-4',
        'sm' => 'p-3',
    ][$padding] ?? throw new InvalidArgumentException("Unknown card padding '{$padding}'");
@endphp
<div {{ $attributes->class(['rounded-xl border border-t-5 border-border/70 bg-surface shadow-sm', $pad, $top]) }}>{{ $slot }}</div>
