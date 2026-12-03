@extends('layouts.app')
@section('title', 'My details')
@section('content')
    <x-page-heading>{{ $isSelf ? 'My details' : $person->name() }}</x-page-heading>

    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif
    @if ($errors->any())
        <x-flash warn>
            <ul class="list-disc pl-5">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
        </x-flash>
    @endif

    @php $action = $isSelf ? '' : '?person='.$person->id; @endphp
    @if (! $isSelf)
        <p class="mb-4 text-sm text-bend-soft">You look after {{ $person->name() }}. <a href="/me" class="text-bend-teal underline">Back to my details</a></p>
    @endif

    <div class="grid items-start gap-4 md:grid-cols-2">
        <x-card tone="teal">
            <form method="POST" action="/me{{ $action }}" class="flex flex-col gap-4">
                @csrf
                @method('PATCH')
                <input type="hidden" name="groups_sent" value="1">
                <x-section-heading tone="orange">About you</x-section-heading>
                <div class="flex flex-wrap gap-2">
                    <x-input label="First name" name="first_name" required maxlength="100" :value="old('first_name', $person->first_name)" />
                    <x-input label="Last name" name="last_name" required maxlength="100" :value="old('last_name', $person->last_name)" />
                </div>
                <div class="flex flex-wrap gap-2">
                    @if ($emailEditable)
                        <x-input label="Email" type="email" name="email" maxlength="255" :value="old('email', $person->email)" />
                    @endif
                    <x-input label="Phone" name="phone" maxlength="50" :value="old('phone', $person->phone)" />
                </div>
                <x-input label="Postal address (if not living at Bend)" name="postal_address" maxlength="500" full :value="old('postal_address', $person->postal_address)" />
                <x-input label="Date of birth (only you, the Secretary and the finance team see this)" type="date" name="birth_date" full :value="old('birth_date', $person->birth_date?->toDateString())" />
                <p class="text-sm text-bend-soft">Only the Secretary and the finance team see your phone, email and date of birth.@if ($isSelf && $emailEditable) Your email is also what you log in with; changing it changes your log-in, and the old address gets a notice.@endif</p>

                <x-section-heading tone="orange">Groups you're part of</x-section-heading>
                @include('register::partials.groups-field', ['groups' => $groups, 'memberOf' => $memberOf])

                <div><x-button>Save</x-button></div>
            </form>
        </x-card>

        <x-card tone="amber">
            <x-section-heading tone="orange">Where you live</x-section-heading>
            <ul class="my-3 flex flex-col gap-2">
                @forelse ($homes as $home)
                    <li>
                        <b>Lot {{ $home['occupancy']->household->lot->lot_no }}, {{ $home['occupancy']->household->label }}</b>:
                        {{ \Modules\Register\Models\Occupancy::ROLES[$home['occupancy']->role] }}
                        @if ($home['help'])<span class="block rounded-lg bg-bend-teal-light px-2 py-1 text-sm text-bend-teal-dark">{{ $home['help'] }}</span>@endif
                        @if ($home['occupancy']->expected_until)<span class="block text-sm text-bend-soft">Staying until about {{ $home['occupancy']->expected_until->format('j M Y') }}</span>@endif
                    </li>
                @empty
                    <li class="text-bend-soft">Not linked to a house yet. If that is wrong, tell the Secretary below.</li>
                @endforelse
            </ul>
            <p class="mb-3 text-sm text-bend-soft">Changing how you live in your own home goes to the Secretary to check, because it affects who owes work hours.</p>
            <details @open($errors->has('where_i_live'))>
                <summary class="w-fit cursor-pointer rounded-lg border border-bend-orange px-2 py-1 text-sm text-bend-orange">Not right?</summary>
                <form method="POST" action="/me/correction{{ $action }}" class="mt-2 flex flex-col gap-2">
                    @csrf
                    <x-input label="What should it be? The Secretary will check and change it." name="where_i_live" required maxlength="255" full :value="old('where_i_live')" :error="$errors->first('where_i_live')" />
                    <div><x-button variant="secondary">Send to the Secretary</x-button></div>
                </form>
            </details>
        </x-card>
    </div>

    @if ($looksAfter->isNotEmpty())
        <x-section-heading tone="teal">People you look after</x-section-heading>
        <ul class="mt-2 list-disc pl-5">
            @foreach ($looksAfter as $child)
                <li><a href="/me?person={{ $child->id }}" class="text-bend-teal underline">{{ $child->name() }}</a></li>
            @endforeach
        </ul>
    @endif
@endsection
