{{-- Published from Laravel and branded for Bend (#231): the name in the header and a Bend footer. --}}
<x-mail::layout>
    {{-- Header --}}
    <x-slot:header>
        <x-mail::header :url="config('app.url')">
            Bend Management System
        </x-mail::header>
    </x-slot:header>

    {{-- Body --}}
    {{ $slot }}

    {{-- Subcopy --}}
    @isset($subcopy)
        <x-slot:subcopy>
            <x-mail::subcopy>
                {{ $subcopy }}
            </x-mail::subcopy>
        </x-slot:subcopy>
    @endisset

    {{-- Footer --}}
    <x-slot:footer>
        <x-mail::footer>
            Sent by the Bend Management System (BMS) at {{ config('app.url') }}.
        </x-mail::footer>
    </x-slot:footer>
</x-mail::layout>
