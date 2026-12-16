{{-- The heading of a card, panel or pop-up (#218): an h2 unless `level` says otherwise. Margins come from the page. --}}
@props(['level' => 2])
@php
    $tag = in_array((int) $level, [2, 3, 4], true) ? 'h'.(int) $level : throw new InvalidArgumentException("Unknown heading level '{$level}'");
@endphp
<{{ $tag }} {{ $attributes->class(['text-lg font-semibold text-heading']) }}>{{ $slot }}</{{ $tag }}>
