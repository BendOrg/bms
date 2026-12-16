{{-- A category that starts closed, so a long page can be seen at a glance.
     The heading looks like x-section-heading and is a real heading (#224), an h2 unless `level` says otherwise;
     `summary` is a short line beside it. --}}
@props(['tone' => 'orange', 'open' => false, 'summary' => null, 'level' => 2])
@php
    $dot = [
        'orange' => 'bg-bend-orange-bright',
        'teal' => 'bg-bend-teal',
        'amber' => 'bg-bend-amber',
        'leaf' => 'bg-bend-leaf',
    ][$tone] ?? throw new InvalidArgumentException("Unknown heading tone '{$tone}'");
    $tag = in_array((int) $level, [2, 3, 4], true) ? 'h'.(int) $level : throw new InvalidArgumentException("Unknown heading level '{$level}'");
@endphp
<details data-section{{ $open ? ' open' : '' }} {{ $attributes->class(['group mb-4 rounded-xl border border-bend-line bg-white/60 print:border-0']) }}>
    <summary class="flex cursor-pointer list-none flex-wrap items-center gap-x-2.5 gap-y-1 rounded-xl px-4 py-3 hover:bg-bend-orange-light focus-visible:outline-2 focus-visible:outline-bend-teal [&::-webkit-details-marker]:hidden">
        <span class="size-3 flex-none rounded-full {{ $dot }}" aria-hidden="true"></span>
        <{{ $tag }} class="text-xl font-semibold text-bend-orange {{ $heading->attributes->get('class') }}">{{ $heading }}</{{ $tag }}>
        @if ($summary !== null)
            <span class="text-sm text-bend-soft">{{ $summary }}</span>
        @endif
        <svg class="ml-auto size-5 flex-none text-bend-soft transition-transform group-open:rotate-180 print:hidden" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 011.06.02L10 11.06l3.71-3.83a.75.75 0 111.08 1.04l-4.25 4.39a.75.75 0 01-1.08 0L5.21 8.27a.75.75 0 01.02-1.06z" clip-rule="evenodd"/></svg>
    </summary>
    <div class="px-4 pb-4">
        {{ $slot }}
    </div>
</details>
