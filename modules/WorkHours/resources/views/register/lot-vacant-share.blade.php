{{-- Slot register.lot: the vacant lot share of this period's work hours, for a viewer who may see it. --}}
<dl class="mb-3">
    <x-fact label="Work hours, vacant lot share">{{ $hoursPeriod->label() }}, so far: {{ $vacantShare->summary() }}</x-fact>
</dl>
