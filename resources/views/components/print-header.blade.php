{{-- The top of every printed page (#230): shown on paper only. A `title` for pages whose screen heading
     does not print; the slot for what the printed copy needs that the screen shows in a form (a period, dates). --}}
@props(['title' => null])
<div {{ $attributes->class(['mb-4 hidden border-b border-bend-line pb-2 print:block']) }}>
    <p class="text-xs text-bend-soft">Bend Management System, printed {{ \Modules\Core\Pages\Format::dateTime(\Modules\Core\Support\BendDate::now()) }}</p>
    @if ($title !== null)
        <p class="text-xl font-bold">{{ $title }}</p>
    @endif
    @if ($slot->isNotEmpty())
        <div class="text-sm">{{ $slot }}</div>
    @endif
</div>
