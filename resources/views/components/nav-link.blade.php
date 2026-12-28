@props(['href', 'current' => false])
{{-- Whether the link is the page's own comes from the Menu, which matches route names (#223). --}}
<a href="{{ $href }}" @if ($current) data-current="true" aria-current="page" @endif {{ $attributes->class([
    'rounded-lg px-3 py-1.5 text-sm no-underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-header-ink',
    'bg-bend-butter font-semibold text-bend-ink shadow-sm' => $current,
    'text-header-ink hover:bg-white/30 md:in-data-menu-panel:hover:bg-info-surface' => ! $current,
]) }}>{{ $slot }}</a>
