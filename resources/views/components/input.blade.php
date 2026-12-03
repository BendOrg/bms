{{-- Label, field and error message. `type` is any input type, or `select` (slot = options), or `textarea` (slot = text).
     Extra attributes go on the field. `wrapper` classes go on the label. `full` makes it fill its row. --}}
@props(['label' => null, 'name', 'type' => 'text', 'error' => null, 'full' => false, 'wrapper' => ''])
@php
    $field = 'rounded-lg border border-bend-line bg-white px-2 py-1'.($full ? ' w-full' : '');
@endphp
<label {{ (new Illuminate\View\ComponentAttributeBag([]))->class(['flex flex-col gap-1 text-sm', 'w-full' => $full, $wrapper]) }}>
    @if ($label !== null){{ $label }}@endif
    @if ($type === 'select')
        <select name="{{ $name }}" {{ $attributes->class([$field]) }}>{{ $slot }}</select>
    @elseif ($type === 'textarea')
        <textarea name="{{ $name }}" {{ $attributes->class([$field]) }}>{{ $slot }}</textarea>
    @else
        <input type="{{ $type }}" name="{{ $name }}" {{ $attributes->class([$field]) }}>
    @endif
    @if ($error)<span class="text-red-700">{{ $error }}</span>@endif
</label>
