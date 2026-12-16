@props(['label', 'items' => [], 'badge' => 0, 'badgeLabel' => null])
@if ($items !== [])
@php
    $current = false;
    // An item's pattern is a string or a list of them; without one it matches its own page and the pages under it.
    foreach ($items as $item) {
        $href = ltrim($item['href'], '/');
        if (request()->is(...(isset($item['pattern']) ? (array) $item['pattern'] : [$href, $href.'/*']))) {
            $current = true;
        }
    }
@endphp
<details data-menu class="relative">
    <summary @if ($current) data-current="true" @endif @class([
        'flex cursor-pointer list-none items-center gap-1 rounded-lg px-3 py-1.5 text-sm [&::-webkit-details-marker]:hidden',
        'bg-bend-butter font-semibold text-bend-ink shadow-sm' => $current,
        'text-white hover:bg-bend-orange-dark' => ! $current,
    ])>{{ $label }}@if ($badge > 0) <span class="rounded-full bg-red-700 px-1.5 text-xs font-bold leading-5 text-white" role="img" aria-label="{{ $badgeLabel ?? $badge }}">{{ $badge }}</span>@endif <span aria-hidden="true">&#9662;</span></summary>
    <div class="absolute left-0 top-full z-20 mt-1 flex min-w-48 max-w-[calc(100vw-2rem)] flex-col gap-0.5 rounded-lg bg-bend-orange p-1 shadow-lg ring-1 ring-white/30">
        @foreach ($items as $item)
            <x-nav-link :href="$item['href']" :pattern="$item['pattern'] ?? null" class="block whitespace-nowrap">{{ $item['label'] }}</x-nav-link>
        @endforeach
    </div>
</details>
@endif
