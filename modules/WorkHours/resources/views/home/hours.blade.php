{{-- The viewer's hours this period, worked out as My hours does (#396); the whole block opens My hours. --}}
<x-card-title>Your work hours</x-card-title>
<a href="{{ route('wh.my-hours', [], false) }}" class="block rounded-lg px-2 py-1.5 no-underline hover:bg-surface-muted focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-focus">
    <x-help as="span" class="block">Hours left this period</x-help>
    @if ($owed > 0)
        <span class="block text-lg font-semibold tabular-nums">@hours($left) h left of @hours($owed) h · due @dayMonth($due)</span>
    @else
        <span class="block font-semibold">No hours owed this period</span>
    @endif
    @foreach ($households as $household)
        <span class="block tabular-nums">{{ $household->label }}: @hours($household->left) h left of @hours($household->owed) h</span>
    @endforeach
</a>
