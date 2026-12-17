{{-- A quiet line of help or explanation (#218): small muted text. Margins and width come from the page.
     `as` picks the element: p (default), span or div for a note inside a line or a box, ul or li for a list. --}}
@props(['as' => 'p'])
@php
    $tag = in_array($as, ['p', 'span', 'div', 'ul', 'li'], true) ? $as : throw new InvalidArgumentException("Unknown help element '{$as}'");
@endphp
<{{ $tag }} {{ $attributes->class(['text-sm text-muted']) }}>{{ $slot }}</{{ $tag }}>
