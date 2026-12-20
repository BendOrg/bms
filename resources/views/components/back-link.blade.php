{{-- A way back, up to the page above or to the period before (#218): a button with an arrow, then the slot. Menu-type links are buttons (#417). --}}
@props(['href'])
<x-button variant="secondary" size="sm" :href="$href" {{ $attributes }}>&larr; {{ $slot }}</x-button>
