{{-- One line of the home page's checklist (#475): a link to where the thing is set, or ticked and quiet once it is done. --}}
@props(['href', 'done' => false])
<li {{ $attributes->class(['flex items-start gap-2.5']) }}>
    @if ($done)
        <x-icon name="check" class="mt-0.5 size-5 flex-none rounded-full bg-info-surface p-0.5 text-info-ink" />
        <span class="text-muted"><span class="sr-only">Done: </span>{{ $slot }}</span>
    @else
        <span class="mt-0.5 size-5 flex-none rounded-full border-2 border-border" aria-hidden="true"></span>
        <x-link :href="$href">{{ $slot }}</x-link>
    @endif
</li>
