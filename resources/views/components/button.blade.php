@props(['variant' => 'primary', 'type' => 'submit'])
@php
    $styles = [
        'primary' => 'bg-bend-orange text-white hover:bg-bend-orange-bright border-transparent',
        'secondary' => 'border-bend-teal bg-white text-bend-teal hover:bg-bend-teal-light hover:text-bend-teal-dark',
        'danger' => 'border-transparent bg-red-700 text-white hover:bg-red-800',
    ][$variant] ?? throw new InvalidArgumentException("Unknown button variant '{$variant}'");
@endphp
<button type="{{ $type }}" {{ $attributes->class(['inline-flex items-center justify-center rounded-lg border px-3 py-1.5 text-sm font-semibold whitespace-nowrap cursor-pointer focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-bend-teal', $styles]) }}>{{ $slot }}</button>
