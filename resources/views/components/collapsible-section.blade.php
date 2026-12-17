{{-- A category that starts closed, so a long page can be seen at a glance.
     The heading looks like x-section-heading and is a real heading (#224), an h2 unless `level` says otherwise;
     `summary` is a short line beside it. An `id` on the heading slot goes on the heading, so a table can be named by it. --}}
@props(['tone' => 'orange', 'open' => false, 'summary' => null, 'level' => 2])
@php
    $dot = \App\View\Tone::dot($tone);
    $tag = in_array((int) $level, [2, 3, 4], true) ? 'h'.(int) $level : throw new InvalidArgumentException("Unknown heading level '{$level}'");
@endphp
<details data-section{{ $open ? ' open' : '' }} {{ $attributes->class(['group mb-4 rounded-xl border border-bend-line bg-white/60 print:border-0']) }}>
    <summary class="flex cursor-pointer list-none flex-wrap items-center gap-x-2.5 gap-y-1 rounded-xl px-4 py-3 hover:bg-bend-orange-light focus-visible:outline-2 focus-visible:outline-focus [&::-webkit-details-marker]:hidden">
        <span class="size-3 flex-none rounded-full {{ $dot }}" aria-hidden="true"></span>
        <{{ $tag }}@if ($heading->attributes->has('id')) id="{{ $heading->attributes->get('id') }}"@endif class="text-xl font-semibold text-bend-orange {{ $heading->attributes->get('class') }}">{{ $heading }}</{{ $tag }}>
        @if ($summary !== null)
            <span class="text-sm text-muted">{{ $summary }}</span>
        @endif
        <x-icon name="chevron-down" class="ml-auto size-5 flex-none text-muted transition-transform group-open:rotate-180 print:hidden" />
    </summary>
    <div class="px-4 pb-4">
        {{ $slot }}
    </div>
</details>
