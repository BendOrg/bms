{{-- A form field (#219): label, notes, error message and the control (<x-input>, or <x-select>/<x-textarea> through
     `type="select"`/`type="textarea"`), in that order, so a button beside the field lines up with it.
     Extra attributes go on the control. `wrapper` classes go on the wrapping element. `full` makes it fill its row.
     The label is tied to the control by id (pass `id` to choose it); the notes and the error are tied by
     aria-describedby, so they are read with the control but are not part of its name. An error marks it aria-invalid.
     - error: by default the form's error for `name` (`values[rate]` reads `values.rate`), from the error bag `bag`.
       A page that shows the error elsewhere, or has two forms with the same field, passes its own, null included.
     - value: by default the old input for `name`, else `value`; `:old="false"` keeps `value` as given. Passwords and
       files never refill. A textarea takes its slot if there is one, else the same value.
     - help: a short line under the label.
     - required and optional (#215): a required field carries `required`; an optional one says so, either in its
       label text or with `optional`, which adds "(optional)" to the label. Unmarked fields are not flagged either way.
     - personal-note: free text officers type that is kept after a person leaves (reasons and notes) says
       "Don't name people here" (#76). The caller decides; the field's name does not. --}}
@php
    // Whether the caller gave an error or a value at all: null is an answer too.
    $errorGiven = $attributes->has('error');
@endphp
@props(['label' => null, 'name', 'type' => 'text', 'error' => null, 'bag' => 'default', 'value' => null, 'old' => true,
    'full' => false, 'wrapper' => '', 'help' => null, 'personalNote' => false, 'optional' => false])
@php
    $key = trim(str_replace(['[]', '[', ']'], ['', '.', ''], $name), '.');
    if (! $errorGiven) {
        $error = isset($errors) ? $errors->getBag($bag)->first($key) : null;
    }
    $refills = $old && ! in_array($type, ['password', 'file', 'select'], true) && request()->hasSession();
    if ($refills) {
        $value = old($key, $value);
    }
    $id = $attributes->get('id') ?? 'field-'.\Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(8));
    $describedBy = array_filter([
        $attributes->get('aria-describedby'),
        $personalNote ? $id.'-hint' : null,
        $help !== null ? $id.'-help' : null,
        $error ? $id.'-error' : null,
    ]);
    $control = $attributes->except(['id', 'aria-describedby'])->merge(array_filter([
        'id' => $id,
        'aria-describedby' => $describedBy === [] ? null : implode(' ', $describedBy),
        'aria-invalid' => $error ? 'true' : null,
        'value' => in_array($type, ['select', 'textarea'], true) ? null : $value,
    ], fn ($v) => $v !== null));
    $text = $type === 'textarea' && $slot->isEmpty() ? (string) $value : $slot;
@endphp
<div class="{{ \Illuminate\Support\Arr::toCssClasses(array_filter(['flex flex-col gap-1 text-sm', 'w-full' => $full, $wrapper])) }}">
    @if ($label !== null)<label for="{{ $id }}">{{ $label }}@if ($optional) <span class="text-bend-soft">(optional)</span>@endif</label>@endif
    @if ($personalNote)<span id="{{ $id }}-hint" class="text-xs text-bend-soft">Don't name people here; it stays after they leave.</span>@endif
    @if ($help !== null)<span id="{{ $id }}-help" class="text-xs text-bend-soft">{{ $help }}</span>@endif
    @if ($error)<span id="{{ $id }}-error" class="font-semibold text-red-700">{{ $error }}</span>@endif
    <x-input :type="$type" :name="$name" :invalid="(bool) $error" :full="$full" :attributes="$control">{{ $text }}</x-input>
</div>
