@props(['href', 'pattern' => null])
@php
    $current = request()->is($pattern ?? ltrim($href, '/'), ...($pattern === null ? [ltrim($href, '/').'/*'] : []));
@endphp
<a href="{{ $href }}" @if ($current) data-current="true" aria-current="page" @endif {{ $attributes->class([
    'rounded-lg px-3 py-1.5 text-sm no-underline',
    'bg-bend-butter font-semibold text-bend-ink shadow-sm' => $current,
    'text-white hover:bg-white/15' => ! $current,
]) }}>{{ $slot }}</a>
