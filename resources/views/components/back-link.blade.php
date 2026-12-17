{{-- A link back, up to the page above or to the period before (#218): an arrow, then the slot. --}}
@props(['href'])
<a {{ $attributes->merge(['href' => $href]) }}>&larr; {{ $slot }}</a>
