@props(['tone' => 'teal'])
@php
    $top = [
        'teal' => 'border-t-bend-teal',
        'amber' => 'border-t-bend-amber',
        'orange' => 'border-t-bend-orange-bright',
        'leaf' => 'border-t-bend-leaf',
    ][$tone] ?? throw new InvalidArgumentException("Unknown card tone '{$tone}'");
@endphp
<div {{ $attributes->class(['rounded-xl border border-t-[5px] border-gray-200/70 bg-white p-4 shadow-sm', $top]) }}>{{ $slot }}</div>
