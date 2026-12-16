{{-- The bare form control, without label or messages: `type` is any input type, or `select` (slot = options),
     or `textarea` (slot = text). `invalid` draws the error border, `full` makes it fill its row. Other attributes go
     on the control. Most forms want <x-field>, which wraps this with label, notes and error (#219). --}}
@props(['name', 'type' => 'text', 'invalid' => false, 'full' => false])
@php
    $control = $attributes->class([
        'rounded-lg border bg-white px-2 py-1 text-base text-bend-ink pointer-coarse:min-h-11',
        'focus:outline-2 focus:outline-offset-1 focus:outline-bend-teal',
        'border-red-700' => (bool) $invalid,
        'border-bend-field' => ! $invalid,
        'w-full' => (bool) $full,
    ]);
@endphp
@if ($type === 'select')
    <select name="{{ $name }}" {{ $control }}>{{ $slot }}</select>
@elseif ($type === 'textarea')
    <textarea name="{{ $name }}" {{ $control }}>{{ $slot }}</textarea>
@else
    <input type="{{ $type }}" name="{{ $name }}" {{ $control }}>
@endif
