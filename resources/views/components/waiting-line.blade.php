{{-- One kind of waiting job on the roles card of the home page (#396): the label, then the count at the right,
     the whole line a link. --}}
@props(['href', 'count'])
<li><a href="{{ $href }}" {{ $attributes->class(['flex items-baseline justify-between gap-3 rounded-lg px-2 py-1.5 no-underline hover:bg-surface-muted focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus']) }}><span>{{ $slot }}</span><span class="font-semibold tabular-nums">{{ $count }}</span></a></li>
