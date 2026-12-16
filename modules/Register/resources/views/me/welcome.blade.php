@extends('layouts.app')
@section('title', 'Welcome to the new BMS!')
@section('content')
    <x-page-heading>Welcome to the new BMS!</x-page-heading>

    @if ($errors->any())
        <x-flash warn>
            <ul class="list-disc pl-5">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
        </x-flash>
    @endif

    <x-card tone="teal" class="max-w-xl">
        <form method="POST" action="/me/confirm" class="flex flex-col gap-4">
            @csrf
            @if ($showGroups)<input type="hidden" name="groups_sent" value="1">@endif
            <p class="text-bend-soft">We've brought your details over from the old system. Please check them: you only need to do this once. Change anything below that is not right. Later you can change your details any time under <b>My details</b>.</p>

            <x-section-heading tone="orange">About you</x-section-heading>
            <div class="flex flex-wrap gap-2">
                <x-input label="First name" autocomplete="given-name" name="first_name" required maxlength="100" :value="old('first_name', $person->first_name)" :error="$errors->first('first_name')" />
                <x-input label="Last name" autocomplete="family-name" name="last_name" required maxlength="100" :value="old('last_name', $person->last_name)" :error="$errors->first('last_name')" />
            </div>

            <x-section-heading tone="orange">Where you live</x-section-heading>
            <div class="rounded-lg bg-bend-teal-light px-3 py-2">{{ $homeText }}</div>
            <p class="text-sm text-bend-soft">The Admin Team keeps where you live. If it is wrong, ask them in person or by email.</p>

            <x-section-heading tone="orange">How to reach you</x-section-heading>
            <div class="flex flex-wrap gap-2">
                <x-input label="Phone" optional autocomplete="tel" type="tel" name="phone" maxlength="50" :value="old('phone', $person->phone)" />
                <x-input label="Mobile" optional autocomplete="tel" type="tel" name="mobile" maxlength="50" :value="old('mobile', $person->mobile)" />
            </div>
            <x-input label="Postal address (if not living at Bend)" autocomplete="street-address" name="address" maxlength="500" full :value="old('address', $person->address)" />
            <dl class="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1">
                <dt class="text-bend-soft">Email</dt><dd>{{ $person->email }}</dd>
            </dl>
            <p class="text-sm text-bend-soft">Only you, the people who look after you and those who keep the contacts see your phone and email. Your email is also what you log in with; to change it, use <a href="/me/email">Change your log-in email</a>.</p>

            @if ($showGroups)
                <x-section-heading tone="orange">Groups you're part of</x-section-heading>
                @include('register::partials.groups-field', ['groups' => $groups, 'memberOf' => $memberOf])
            @endif

            <div><x-button>All correct, save</x-button></div>
        </form>
    </x-card>
@endsection
