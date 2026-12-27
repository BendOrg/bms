{{-- The page's one heading. `sub` puts a second, smaller line under it, such as a period, so a long heading breaks where it should (#417). --}}
@props(['sub' => null])
<h1 {{ $attributes->class(['mt-2 mb-4 inline-block border-b-4 border-bend-amber pb-0.5 text-3xl font-bold text-bend-teal-dark']) }}>{{ $slot }}@if ($sub !== null)<span class="sr-only">:</span> <span class="block text-xl font-semibold">{{ $sub }}</span>@endif</h1>
