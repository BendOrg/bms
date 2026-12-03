@props(['tone' => 'orange'])
@php
    $dot = [
        'orange' => 'bg-bend-orange-bright',
        'teal' => 'bg-bend-teal',
        'amber' => 'bg-bend-amber',
        'leaf' => 'bg-bend-leaf',
    ][$tone] ?? throw new InvalidArgumentException("Unknown heading tone '{$tone}'");
@endphp
<h2 {{ $attributes->class(['mt-7 mb-2 flex items-center gap-2.5 text-xl font-semibold text-bend-orange']) }}><span class="size-3 flex-none rounded-full {{ $dot }}" aria-hidden="true"></span>{{ $slot }}</h2>
