{{-- A link on, to the period after (#218): the slot, then an arrow. --}}
@props(['href'])
<a {{ $attributes->merge(['href' => $href]) }}>{{ $slot }} &rarr;</a>
