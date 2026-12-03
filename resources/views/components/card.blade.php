@props(['tone' => 'teal', 'padding' => 'md'])
@php
    $top = [
        'teal' => 'border-t-bend-teal',
        'amber' => 'border-t-bend-amber',
        'orange' => 'border-t-bend-orange-bright',
        'leaf' => 'border-t-bend-leaf',
    ][$tone] ?? throw new InvalidArgumentException("Unknown card tone '{$tone}'");
    $pad = [
        'md' => 'p-4',
        'sm' => 'p-3',
    ][$padding] ?? throw new InvalidArgumentException("Unknown card padding '{$padding}'");
@endphp
<div {{ $attributes->class(['rounded-xl border border-t-[5px] border-gray-200/70 bg-white shadow-sm', $pad, $top]) }}>{{ $slot }}</div>
