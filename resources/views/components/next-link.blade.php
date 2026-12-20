{{-- A way on, to the period after (#218): a button with the slot, then an arrow. Menu-type links are buttons (#417). --}}
@props(['href'])
<x-button variant="secondary" size="sm" :href="$href" {{ $attributes }}>{{ $slot }} &rarr;</x-button>
