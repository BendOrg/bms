{{-- Fields side by side, wrapping on a narrow screen, lined up on their bottom edge so a button beside them
     sits level with the controls (#218). `tight` puts them closer together. `as="form"` makes the row the form
     itself (method, action and the rest go on it). --}}
@props(['tight' => false, 'as' => 'div'])
@php
    $tag = in_array($as, ['div', 'form'], true) ? $as : throw new InvalidArgumentException("Unknown form row element '{$as}'");
@endphp
<{{ $tag }} {{ $attributes->class(['flex flex-wrap items-end', 'gap-2' => $tight, 'gap-3' => ! $tight]) }}>{{ $slot }}</{{ $tag }}>
