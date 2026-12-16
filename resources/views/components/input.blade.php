{{-- Label, hint, error message and field (in that order, so a button beside the field lines up with it). `type` is any input type, or `select` (slot = options), or `textarea` (slot = text).
     Extra attributes go on the field. `wrapper` classes go on the wrapping element. `full` makes it fill its row.
     The label is tied to the field by id (pass `id` to choose it); the hint and the error are tied by aria-describedby,
     so they are read with the field but are not part of its name. An error marks the field aria-invalid.
     Required and optional (#215): a required field carries `required`; an optional one says so, either in its
     label text or with `optional`, which adds "(optional)" to the label. Unmarked fields are not flagged either way.
     Fields officers type free text into (reasons and notes) show "Don't name people here" (#76): it is
     automatic by field name; pass :hint="false" for a field that is not kept after a person leaves, or
     :hint="true" to force it. --}}
@props(['label' => null, 'name', 'type' => 'text', 'error' => null, 'full' => false, 'wrapper' => '', 'hint' => null, 'optional' => false])
@php
    $hint ??= in_array($name, ['reason', 'note', 'notes', 'difference_reason', 'details', 'bills_note'], true);
    $id = $attributes->get('id') ?? 'field-'.\Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(8));
    $describedBy = array_filter([
        $attributes->get('aria-describedby'),
        $hint ? $id.'-hint' : null,
        $error ? $id.'-error' : null,
    ]);
    $field = $attributes->except(['id', 'aria-describedby'])->class([
        'rounded-lg border bg-white px-2 py-1 text-base text-bend-ink pointer-coarse:min-h-11',
        'focus:outline-2 focus:outline-offset-1 focus:outline-bend-teal',
        'border-red-700' => (bool) $error,
        'border-bend-field' => ! $error,
        'w-full' => $full,
    ])->merge(array_filter([
        'id' => $id,
        'aria-describedby' => $describedBy === [] ? null : implode(' ', $describedBy),
        'aria-invalid' => $error ? 'true' : null,
    ]));
@endphp
<div {{ (new Illuminate\View\ComponentAttributeBag([]))->class(['flex flex-col gap-1 text-sm', 'w-full' => $full, $wrapper]) }}>
    @if ($label !== null)<label for="{{ $id }}">{{ $label }}@if ($optional) <span class="text-bend-soft">(optional)</span>@endif</label>@endif
    @if ($hint)<span id="{{ $id }}-hint" class="text-xs text-bend-soft">Don't name people here; it stays after they leave.</span>@endif
    @if ($error)<span id="{{ $id }}-error" class="font-semibold text-red-700">{{ $error }}</span>@endif
    @if ($type === 'select')
        <select name="{{ $name }}" {{ $field }}>{{ $slot }}</select>
    @elseif ($type === 'textarea')
        <textarea name="{{ $name }}" {{ $field }}>{{ $slot }}</textarea>
    @else
        <input type="{{ $type }}" name="{{ $name }}" {{ $field }}>
    @endif
</div>
