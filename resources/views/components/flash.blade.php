{{-- Default: butter with amber edge (status). `warn`: peach with orange edge. --}}
@props(['warn' => false])
<p {{ $attributes->class([
    'mb-4 rounded-lg border-l-4 px-3.5 py-2.5 text-sm text-bend-ink',
    'border-bend-amber bg-bend-butter' => ! $warn,
    'border-bend-orange-bright bg-bend-peach' => $warn,
]) }}>{{ $slot }}</p>
