{{-- A rounded, coloured dropdown that picks what a page shows, such as whose hours or which period (#381). It has no
     visible label, so `label` names it for screen readers; the slot is the options. `tone` is one of the Bend tones. --}}
@props(['name', 'label', 'tone' => 'teal'])
<select name="{{ $name }}" aria-label="{{ $label }}" {{ $attributes->class(['cursor-pointer rounded-full border px-3 py-1.5 text-sm font-semibold pointer-coarse:min-h-11 focus:outline-2 focus:outline-offset-1 focus:outline-focus', \App\View\Tone::pill($tone)]) }}>{{ $slot }}</select>
