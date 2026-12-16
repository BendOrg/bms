@props(['tone' => 'orange'])
<h2 {{ $attributes->class(['mt-7 mb-2 flex items-center gap-2.5 text-xl font-semibold text-bend-orange']) }}><span class="size-3 flex-none rounded-full {{ \App\View\Tone::dot($tone) }}" aria-hidden="true"></span>{{ $slot }}</h2>
