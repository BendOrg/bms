{{-- A box round a group of fields, with its legend (#218). The fields stack with a small gap; `:stack="false"`
     leaves their layout to the slot. `gap` is 1 or 2 (default). --}}
@props(['legend', 'stack' => true, 'gap' => 2])
<fieldset {{ $attributes->class(['rounded-lg border border-divider p-3', 'flex flex-col' => $stack, 'gap-1' => $stack && (int) $gap === 1, 'gap-2' => $stack && (int) $gap !== 1]) }}>
    <legend class="px-1 text-sm font-semibold text-heading">{{ $legend }}</legend>
    {{ $slot }}
</fieldset>
