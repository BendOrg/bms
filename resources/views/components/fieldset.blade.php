{{-- A group of fields with its legend (#218). By default a box: the fields stack with a small gap and the legend
     is a small heading. `:stack="false"` leaves their layout to the slot; `gap` is 1 or 2 (default).
     `:box="false"` draws no box, for a group inside a form's own flow; its legend then takes only `legend-class`. --}}
@props(['legend', 'stack' => true, 'gap' => 2, 'box' => true, 'legendClass' => null])
@php
    $legendClasses = trim(($box ? 'px-1 text-sm font-semibold text-heading' : '').' '.($legendClass ?? ''));
@endphp
<fieldset {{ $attributes->class(['rounded-lg border border-divider p-3' => $box, 'flex flex-col' => $stack, 'gap-1' => $stack && (int) $gap === 1, 'gap-2' => $stack && (int) $gap !== 1]) }}>
    <legend{!! $legendClasses !== '' ? ' class="'.e($legendClasses).'"' : '' !!}>{{ $legend }}</legend>
    {{ $slot }}
</fieldset>
