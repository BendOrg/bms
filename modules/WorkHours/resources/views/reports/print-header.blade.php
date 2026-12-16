{{-- Print only: the period and the settings in force, under the shared print header. Needs $period, $settingsInForce and $heading. --}}
<x-print-header :title="'Bend work hours: '.$heading">
    <p>Period {{ $period->label() }} (@date($period->start) to @date($period->end)).</p>
    <p class="mt-2 text-xs font-semibold">Settings in force</p>
    <ul class="grid grid-cols-2 gap-x-6 text-xs">
        @foreach ($settingsInForce as $setting)
            <li>{{ $setting['label'] }}: <span class="font-semibold">{{ $setting['value'] }}</span></li>
        @endforeach
    </ul>
</x-print-header>
