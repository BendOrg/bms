{{-- Print only: the period, the date printed and the settings in force. Needs $period, $settingsInForce and $heading. --}}
<div class="hidden print:block mb-4">
    <p class="text-xl font-bold">Bend work hours: {{ $heading }}</p>
    <p class="text-sm">Period {{ $period->label() }} ({{ $period->start->format('j M Y') }} to {{ $period->end->format('j M Y') }}). Printed {{ now()->format('j F Y') }}.</p>
    <p class="mt-2 text-xs font-semibold">Settings in force</p>
    <ul class="grid grid-cols-2 gap-x-6 text-xs">
        @foreach ($settingsInForce as $setting)
            <li>{{ $setting['label'] }}: <span class="font-semibold">{{ $setting['value'] }}</span></li>
        @endforeach
    </ul>
</div>
