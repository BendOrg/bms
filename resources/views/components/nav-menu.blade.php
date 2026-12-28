@props(['label', 'items' => [], 'current' => false, 'badge' => 0, 'badgeLabel' => null])
{{-- Each item is ['label', 'href', 'current']; the Menu works out which page is current from route names (#223). --}}
@if ($items !== [])
<details data-menu class="relative">
    <summary @if ($current) data-current="true" @endif @class([
        'flex cursor-pointer list-none items-center gap-1 rounded-lg px-3 py-1.5 text-sm focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-header-ink [&::-webkit-details-marker]:hidden',
        'bg-bend-butter font-semibold text-bend-ink shadow-sm' => $current,
        'text-header-ink hover:bg-white/30' => ! $current,
    ])>{{ $label }}@if ($badge > 0) <span class="rounded-full bg-danger px-1.5 text-xs font-bold leading-5 text-white" role="img" aria-label="{{ $badgeLabel ?? $badge }}">{{ $badge }}</span>@endif <span aria-hidden="true">&#9662;</span></summary>
    {{-- On a wide screen the items fold out below the label (to the left when the right edge is near, menu.ts);
         on a phone the menu is a column, and they fold out in place, indented. --}}
    <div data-menu-panel class="z-20 mt-1 flex flex-col gap-0.5 rounded-lg p-1 max-md:ml-3 max-md:border-l-2 max-md:border-header-ink/40 md:absolute md:top-full md:left-0 md:min-w-48 md:max-w-[calc(100vw-2rem)] md:bg-surface md:shadow-lg md:ring-1 md:ring-border md:data-align-end:right-0 md:data-align-end:left-auto">
        @foreach ($items as $item)
            <x-nav-link :href="$item['href']" :current="$item['current'] ?? false" class="block md:whitespace-nowrap">{{ $item['label'] }}</x-nav-link>
        @endforeach
    </div>
</details>
@endif
