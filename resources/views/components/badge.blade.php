@props(['kind' => 'muted'])
@php
    $styles = [
        'signed' => 'bg-bend-leaf-light text-[#2F6B28]',
        'warn' => 'bg-bend-butter text-[#6B4500]',
        'muted' => 'bg-gray-100 text-bend-soft',
    ][$kind] ?? throw new InvalidArgumentException("Unknown badge kind '{$kind}'");
@endphp
<span {{ $attributes->class(['inline-block rounded-full px-2 py-0.5 text-xs font-semibold', $styles]) }}>{{ $slot }}</span>
