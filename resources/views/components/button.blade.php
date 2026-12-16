@props(['variant' => 'primary', 'size' => 'md', 'type' => 'submit'])
@php
    $styles = [
        'primary' => 'bg-bend-orange text-white hover:bg-bend-orange-bright border-transparent',
        'secondary' => 'border-bend-teal bg-white text-bend-teal hover:bg-bend-teal-light hover:text-bend-teal-dark',
        'danger' => 'border-transparent bg-red-700 text-white hover:bg-red-800',
    ][$variant] ?? throw new InvalidArgumentException("Unknown button variant '{$variant}'");
    $sizes = [
        'md' => 'px-3 py-1.5 text-sm',
        'sm' => 'px-2 py-1 text-sm',
    ][$size] ?? throw new InvalidArgumentException("Unknown button size '{$size}'");
@endphp
<button type="{{ $type }}" {{ $attributes->class(['inline-flex items-center justify-center rounded-lg border font-semibold whitespace-nowrap cursor-pointer focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-bend-teal disabled:cursor-wait disabled:opacity-60', $sizes, $styles]) }}>{{ $slot }}</button>
