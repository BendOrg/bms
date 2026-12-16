@props(['href', 'current' => false])
{{-- Whether the link is the page's own comes from the Menu, which matches route names (#223). --}}
<a href="{{ $href }}" @if ($current) data-current="true" aria-current="page" @endif {{ $attributes->class([
    'rounded-lg px-3 py-1.5 text-sm no-underline',
    'bg-bend-butter font-semibold text-bend-ink shadow-sm' => $current,
    'text-white hover:bg-bend-orange-dark' => ! $current,
]) }}>{{ $slot }}</a>
