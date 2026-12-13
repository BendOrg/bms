{{-- Label, field and error message. `type` is any input type, or `select` (slot = options), or `textarea` (slot = text).
     Extra attributes go on the field. `wrapper` classes go on the label. `full` makes it fill its row.
     Fields officers type free text into (reasons and notes) show "Don't name people here" (#76): it is
     automatic by field name; pass :hint="false" for a field that is not kept after a person leaves, or
     :hint="true" to force it. --}}
@props(['label' => null, 'name', 'type' => 'text', 'error' => null, 'full' => false, 'wrapper' => '', 'hint' => null])
@php
    $hint ??= in_array($name, ['reason', 'note', 'notes', 'difference_reason', 'details', 'bills_note'], true);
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
    @if ($hint)<span class="text-xs text-bend-soft">Don't name people here; it stays after they leave.</span>@endif
    @if ($error)<span class="text-red-700">{{ $error }}</span>@endif
</label>
