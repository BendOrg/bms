@extends('layouts.app')
@section('title', 'Welcome to the new BMS!')
@section('content')
    <x-page-heading>Welcome to the new BMS!</x-page-heading>


    <x-card tone="teal" class="max-w-xl">
        <form method="POST" action="{{ route('register.me.confirm', [], false) }}" class="flex flex-col gap-4">
            @csrf
                        <p class="text-muted">We've brought your details over from the old system. Please check them: you only need to do this once. Change anything below that is not right. Later you can change your details any time under <b>My details</b>.</p>

            <x-section-heading tone="orange">About you</x-section-heading>
            <div class="flex flex-wrap gap-2">
                <x-field label="First name" autocomplete="given-name" name="first_name" required maxlength="100" :value="$person->first_name" />
                <x-field label="Last name" autocomplete="family-name" name="last_name" required maxlength="100" :value="$person->last_name" />
            </div>

            <x-section-heading tone="orange">Where you live</x-section-heading>
            <div class="rounded-lg bg-info-surface px-3 py-2">{{ $homeText }}</div>
            <x-help>Whoever keeps the register records where you live. If it is wrong, ask them in person or by email.</x-help>

            <x-section-heading tone="orange">How to reach you</x-section-heading>
            <div class="flex flex-wrap gap-2">
                <x-field label="Phone" optional autocomplete="tel" type="tel" name="phone" maxlength="50" :value="$person->phone" />
                <x-field label="Mobile" optional autocomplete="tel" type="tel" name="mobile" maxlength="50" :value="$person->mobile" />
            </div>
            <x-field label="Postal address (if not living at Bend)" autocomplete="street-address" name="address" maxlength="500" full :value="$person->address" />
            <dl class="grid grid-cols-label gap-x-3 gap-y-1">
                <dt class="text-muted">Email</dt><dd>{{ $person->email }}</dd>
            </dl>
            <x-help>Only you, the people who look after you and those who keep the contacts see your phone and email. Your email is also what you log in with; to change it, use <a href="{{ route('core.me.email', [], false) }}">Change your log-in email</a>.</x-help>

            <div><x-button>All correct, save</x-button></div>
        </form>
    </x-card>

    @if ($showGroups)
        {{-- Its buttons are forms of their own, so it cannot sit inside the details form. --}}
        <x-card tone="teal" class="mt-4 max-w-xl">
            <x-section-heading tone="orange">Groups you're part of</x-section-heading>
            @include('groups::partials.my-groups', ['groups' => $groups, 'memberOf' => $memberOf, 'waiting' => $waiting, 'roleGroups' => $roleGroups, 'person' => $person, 'isSelf' => true])
        </x-card>
    @endif
@endsection
