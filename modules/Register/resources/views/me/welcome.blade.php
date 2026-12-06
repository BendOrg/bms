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
            <p class="text-bend-soft">We've brought your details over from the old system. Please check them: you only need to do this once. Change anything that is not right. Later you can change your details any time under <b>My details</b>.</p>

            <x-section-heading tone="orange">About you</x-section-heading>
            <div class="flex flex-wrap gap-2">
                <x-input label="First name" name="first_name" required maxlength="100" :value="old('first_name', $person->first_name)" />
                <x-input label="Last name" name="last_name" required maxlength="100" :value="old('last_name', $person->last_name)" />
            </div>

            <x-section-heading tone="orange">Where you live</x-section-heading>
            <div class="rounded-lg bg-bend-teal-light px-3 py-2">{{ $homeText }}</div>
            <details @open($errors->has('where_i_live') || old('where_i_live'))>
                <summary class="w-fit cursor-pointer rounded-lg border border-bend-orange px-2 py-1 text-sm text-bend-orange">Not right?</summary>
                <div class="mt-2">
                    <x-input label="What should it be? The Secretary will check and change it." name="where_i_live" maxlength="255" full :value="old('where_i_live')" :error="$errors->first('where_i_live')" />
                </div>
            </details>

            <x-section-heading tone="orange">How to reach you</x-section-heading>
            <div class="flex flex-wrap gap-2">
                <x-input label="Phone" type="tel" name="phone" maxlength="50" :value="old('phone', $person->phone)" />
                <x-input label="Email" type="email" name="email" required maxlength="255" :value="old('email', $person->email)" :error="$errors->first('email')" />
            </div>
            <p class="text-sm text-bend-soft">Only the Secretary and the finance team see your phone and email. Your email is also what you log in with.</p>

            @if ($showGroups)
                <x-section-heading tone="orange">Groups you're part of</x-section-heading>
                @include('register::partials.groups-field', ['groups' => $groups, 'memberOf' => $memberOf])
            @endif

            <div><x-button>All correct, save</x-button></div>
        </form>
    </x-card>
@endsection
