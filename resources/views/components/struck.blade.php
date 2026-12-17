{{-- A table cell, or a whole row, of a withdrawn record (#218): struck through when `when` is true, so the
     record stays in view but reads as no longer counting. A row (`as="tr"`) is also muted. --}}
@props(['when' => false, 'as' => 'td'])
@php
    $tag = in_array($as, ['td', 'tr'], true) ? $as : throw new InvalidArgumentException("Unknown struck element '{$as}'");
@endphp
<{{ $tag }} {{ $attributes->class(['line-through' => $when, 'text-muted' => $when && $tag === 'tr']) }}>{{ $slot }}</{{ $tag }}>
