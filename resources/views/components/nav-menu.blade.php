@props(['label', 'items' => [], 'current' => false, 'badge' => 0, 'badgeLabel' => null])
{{-- Each item is ['label', 'href', 'current']; the Menu works out which page is current from route names (#223). --}}
@if ($items !== [])
<details data-menu class="relative">
    <summary @if ($current) data-current="true" @endif @class([
        'flex cursor-pointer list-none items-center gap-1 rounded-lg px-3 py-1.5 text-sm [&::-webkit-details-marker]:hidden',
        'bg-bend-butter font-semibold text-bend-ink shadow-sm' => $current,
        'text-white hover:bg-bend-orange-dark' => ! $current,
    ])>{{ $label }}@if ($badge > 0) <span class="rounded-full bg-red-700 px-1.5 text-xs font-bold leading-5 text-white" role="img" aria-label="{{ $badgeLabel ?? $badge }}">{{ $badge }}</span>@endif <span aria-hidden="true">&#9662;</span></summary>
    {{-- On a wide screen the items fold out below the label (to the left when the right edge is near, menu.ts);
         on a phone the menu is a column, and they fold out in place, indented. --}}
    <div data-menu-panel class="z-20 mt-1 flex flex-col gap-0.5 rounded-lg bg-bend-orange p-1 max-md:ml-3 max-md:border-l-2 max-md:border-white/40 md:absolute md:top-full md:left-0 md:min-w-48 md:max-w-[calc(100vw-2rem)] md:shadow-lg md:ring-1 md:ring-white/30 md:data-align-end:right-0 md:data-align-end:left-auto">
        @foreach ($items as $item)
            <x-nav-link :href="$item['href']" :current="$item['current'] ?? false" class="block md:whitespace-nowrap">{{ $item['label'] }}</x-nav-link>
        @endforeach
    </div>
</details>
@endif
