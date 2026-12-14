{{-- One line of a fact sheet: a label, its value, and quiet actions on the right. Use inside <dl class="divide-y ...">. --}}
@props(['label'])
<div class="flex flex-wrap items-baseline gap-x-4 gap-y-1 py-2 sm:flex-nowrap">
    <dt class="w-44 flex-none text-sm text-bend-soft">{{ $label }}</dt>
    <dd class="min-w-0 flex-1">{{ $slot }}</dd>
    @isset($actions)
        <dd class="flex flex-wrap items-baseline gap-x-3 gap-y-1 text-sm sm:justify-end print:hidden">{{ $actions }}</dd>
    @endisset
</div>
