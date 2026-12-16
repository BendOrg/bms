@props(['href', 'pattern' => null])
@php
    // $pattern is a string or a list of them; without one the link matches its own page and the pages under it.
    $current = request()->is(...($pattern === null ? [ltrim($href, '/'), ltrim($href, '/').'/*'] : (array) $pattern));
@endphp
<a href="{{ $href }}" @if ($current) data-current="true" aria-current="page" @endif {{ $attributes->class([
    'rounded-lg px-3 py-1.5 text-sm no-underline',
    'bg-bend-butter font-semibold text-bend-ink shadow-sm' => $current,
    'text-white hover:bg-bend-orange-dark' => ! $current,
]) }}>{{ $slot }}</a>
