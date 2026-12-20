{{-- Slot register.lot.household: this period's work hours of the household, for a viewer who may see them. --}}
<x-fact label="Work hours">
    {{ $hoursPeriod->label() }}, so far: {{ $hours->summary() }}
    @if ($hours->people !== null)
        @foreach ($hours->people as $person)
            <span class="block text-sm">{{ $person->name }}: {{ $person->summary() }}</span>
        @endforeach
    @endif
    <x-slot:actions>
        <x-button variant="secondary" size="sm" :href="route('wh.my-hours', [], false)">Earlier periods on My hours</x-button>
    </x-slot:actions>
</x-fact>
