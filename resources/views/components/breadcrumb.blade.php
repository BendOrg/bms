{{-- The way back above a page heading (#218): the pages above this one, each a link, then this page's name (the slot).
     `trail` is a list of [label, address] pairs, from the top down. --}}
@props(['trail' => []])
<nav aria-label="Breadcrumb" {{ $attributes->class(['text-sm text-muted']) }}>@foreach ($trail as [$label, $href])<a href="{{ $href }}">{{ $label }}</a> › @endforeach{{ $slot }}</nav>
