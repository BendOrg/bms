{{-- A heading inside a page (#218), for what is not a section heading or a card title. `level` is 2, 3 or 4.
     `size`: lg (default), base, 2xl, or caps (small capitals, for a label over a group). `colour`: heading
     (default), muted, or body (the text colour around it). Margins come from the page. --}}
@props(['level' => 2, 'size' => 'lg', 'colour' => 'heading'])
@php
    $tag = in_array((int) $level, [2, 3, 4], true) ? 'h'.(int) $level : throw new InvalidArgumentException("Unknown heading level '{$level}'");
    $sizeClass = [
        'lg' => 'text-lg font-semibold',
        'base' => 'text-base font-semibold',
        '2xl' => 'text-2xl font-bold',
        'caps' => 'text-sm font-semibold uppercase tracking-wide',
    ][$size] ?? throw new InvalidArgumentException("Unknown heading size '{$size}'");
    $colours = ['heading' => 'text-heading', 'muted' => 'text-muted', 'body' => ''];
    $colourClass = array_key_exists($colour, $colours) ? $colours[$colour] : throw new InvalidArgumentException("Unknown heading colour '{$colour}'");
@endphp
<{{ $tag }} {{ $attributes->class([$sizeClass, $colourClass]) }}>{{ $slot }}</{{ $tag }}>
