@extends('layouts.app')
@section('title', 'My details')
@section('content')
    <x-page-heading>{{ $isSelf ? 'My details' : $person->name }}</x-page-heading>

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
        <p class="mb-4 text-sm text-bend-soft">You look after {{ $person->name }}. <a href="/me">Back to my details</a></p>
    @endif

    <div class="grid items-start gap-4 md:grid-cols-2">
        <x-card tone="teal">
            @if ($readOnly)
                {{-- The auditor reads and never changes anything, their own details included. --}}
                <div class="flex flex-col gap-4">
                    <x-section-heading tone="orange">{{ $isSelf ? 'About you' : 'About '.$person->name }}</x-section-heading>
                    <dl class="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1">
                        <dt class="text-bend-soft">Name</dt><dd>{{ $person->name }}</dd>
                        <dt class="text-bend-soft">Email</dt><dd>{{ $email ?? 'none' }}</dd>
                        <dt class="text-bend-soft">Phone</dt><dd>{{ $person->phone ?? 'none' }}</dd>
                        <dt class="text-bend-soft">Mobile</dt><dd>{{ $person->mobile ?? 'none' }}</dd>
                        <dt class="text-bend-soft">Postal address</dt><dd>{{ $person->address ?? 'none' }}</dd>
                        <dt class="text-bend-soft">Address for service</dt><dd>{{ $person->address_for_service ?? 'none' }}</dd>
                    </dl>
                    <p class="text-sm text-bend-soft">You can read your details but not change them. If a detail is wrong, ask the Admin Team in person or by email.</p>
                </div>
            @else
            <form method="POST" action="/me{{ $action }}" class="flex flex-col gap-4">
                @csrf
                @method('PATCH')
                @if ($showGroups)<input type="hidden" name="groups_sent" value="1">@endif
                <x-section-heading tone="orange">{{ $isSelf ? 'About you' : 'About '.$person->name }}</x-section-heading>
                <div class="flex flex-wrap gap-2">
                    <x-input label="First name" :autocomplete="$isSelf ? 'given-name' : 'off'" name="first_name" required maxlength="100" :value="old('first_name', $person->first_name)" :error="$errors->first('first_name')" />
                    <x-input label="Last name" :autocomplete="$isSelf ? 'family-name' : 'off'" name="last_name" required maxlength="100" :value="old('last_name', $person->last_name)" :error="$errors->first('last_name')" />
                </div>
                @unless ($emailEditable)
                    <dl class="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1">
                        <dt class="text-bend-soft">Email</dt><dd>{{ $email }}</dd>
                    </dl>
                    @if ($isSelf)
                        <p class="text-sm text-bend-soft">Your email is also your log-in. <a href="/me/email" class="text-bend-teal underline">Change your log-in email</a></p>
                    @else
                        <p class="text-sm text-bend-soft">{{ $person->first_name }}'s email is also their log-in, so {{ $person->first_name }} or a system admin changes it.</p>
                    @endif
                @endunless
                <div class="flex flex-wrap gap-2">
                    @if ($emailEditable)
                        <x-input label="Email" :autocomplete="$isSelf ? 'email' : 'off'" type="email" name="email" maxlength="255" :value="old('email', $email)" :error="$errors->first('email')" />
                    @endif
                    <x-input label="Phone" optional :autocomplete="$isSelf ? 'tel' : 'off'" type="tel" name="phone" maxlength="50" :value="old('phone', $person->phone)" />
                    <x-input label="Mobile" optional :autocomplete="$isSelf ? 'tel' : 'off'" type="tel" name="mobile" maxlength="50" :value="old('mobile', $person->mobile)" />
                </div>
                <x-input label="Postal address (if not living at Bend)" :autocomplete="$isSelf ? 'street-address' : 'off'" name="address" maxlength="500" full :value="old('address', $person->address)" />
                <x-input label="Address for service (optional)" autocomplete="off" name="address_for_service" maxlength="500" full :value="old('address_for_service', $person->address_for_service)" />
                <p class="text-sm text-bend-soft">Where Bend sends formal notices, if not your postal address.</p>
                @if ($isSelf)
                    <p class="text-sm text-bend-soft">Only you, the people who look after you and those who keep the contacts see your phone and email. Your email is also what you log in with.</p>
                @else
                    <p class="text-sm text-bend-soft">Only {{ $person->first_name }}, the people who look after {{ $person->first_name }} (you among them) and those who keep the contacts see {{ $person->first_name }}'s phone and email.</p>
                @endif

                @if ($showGroups)
                    <x-section-heading tone="orange">{{ $isSelf ? "Groups you're part of" : 'Groups '.$person->name.' is part of' }}</x-section-heading>
                    @include('register::partials.groups-field', ['groups' => $groups, 'memberOf' => $memberOf])
                @endif

                <div><x-button>Save</x-button></div>
            </form>
            @endif
        </x-card>

        <x-card tone="amber">
            <x-section-heading tone="orange">{{ $isSelf ? 'Where you live' : 'Where '.$person->name.' lives' }}</x-section-heading>
            <ul class="my-3 flex flex-col gap-2">
                @forelse ($homes as $home)
                    <li>
                        <b>Lot {{ $home['occupancy']->household->lot->lot_no }}, {{ $home['occupancy']->household->label }}</b>:
                        {{ \Modules\Register\Models\Occupancy::ROLES[$home['occupancy']->role] }}
                        @if ($home['help'])
                            <span class="block rounded-lg bg-bend-teal-light px-2 py-1 text-sm text-bend-teal-dark">{{ $home['help'] }}</span>
                        @else
                            @module('workhours')
                                <span class="block rounded-lg bg-bend-butter px-2 py-1 text-sm text-bend-ink">Work-hours roles are not set yet; ask the Finance Team.</span>
                            @endmodule
                        @endif
                        @if ($home['occupancy']->expected_until)<span class="block text-sm text-bend-soft">Staying until about {{ $home['occupancy']->expected_until->format('j M Y') }}</span>@endif
                        @if ($isSelf && ! $readOnly && ! auth()->user()->isLeavingUser() && $stays->contains('id', $home['occupancy']->id))
                            <form method="POST" action="/me/stays/{{ $home['occupancy']->id }}/leave" class="mt-1">
                                @csrf
                                <x-button variant="secondary" size="sm">I've left</x-button>
                            </form>
                        @endif
                    </li>
                @empty
                    <li class="text-bend-soft">Not linked to a house yet.</li>
                @endforelse
            </ul>
            @if ($isSelf)
                <p class="mb-3 text-sm text-bend-soft">If this is not right, ask the Admin Team in person or by email. Changing how you live in your own home is their job.</p>
            @else
                <p class="mb-3 text-sm text-bend-soft">If this is not right, ask the Admin Team in person or by email. They change where {{ $person->first_name }} lives.</p>
            @endif

            {{-- A leaving user records no stays, and nobody without edit-my-details changes anything. --}}
            @if ($isSelf && ! $readOnly && ! auth()->user()->isLeavingUser())
                <details class="mt-4" @if ($errors->has('household_id') || $errors->has('role') || $errors->has('expected_until')) open @endif>
                    <summary class="w-fit cursor-pointer rounded-lg border border-bend-teal px-2 py-1 text-sm text-bend-teal">Staying at another house for a while?</summary>
                    <form method="POST" action="/me/stays" class="mt-2 flex flex-col gap-2">
                        @csrf
                        <p class="text-sm text-bend-soft">As a visitor, a house-sitter or something else. Your own home is not changed here. The Admin Team sees each stay recorded here. To see that lot's page, ask its owner or the Admin Team to record your stay.</p>
                        <x-input type="select" label="Which house?" name="household_id" required full :error="$errors->first('household_id')">
                            <option value="">Choose a house</option>
                            @foreach ($stayHouseholds as $household)
                                <option value="{{ $household->id }}" @selected((int) old('household_id') === $household->id)>Lot {{ $household->lot->lot_no }}, {{ $household->label }}</option>
                            @endforeach
                        </x-input>
                        <x-input type="select" label="How are you staying?" name="role" required full :error="$errors->first('role')">
                            @foreach (\Modules\Register\Http\Controllers\StayController::ROLES as $role)
                                <option value="{{ $role }}" @selected(old('role', 'house_sitter') === $role)>{{ \Modules\Register\Models\Occupancy::ROLES[$role] }}</option>
                            @endforeach
                        </x-input>
                        <x-input type="date" label="Until about" name="expected_until" required full :value="old('expected_until')" :error="$errors->first('expected_until')" />
                        <div><x-button>Record my stay</x-button></div>
                    </form>
                </details>
            @endif
        </x-card>
    </div>

    {{-- Two-step log-in is for the person themself; a carer never sets it up for someone else. --}}
    @if ($isSelf)
        @include('core::two-step._my-details')
    @endif

    {{-- Anyone may ask for their own data to go, the read-only auditor included. --}}
        <x-collapsible-section tone="amber" id="removal" :open="$errors->has('removal') || $errors->has('reason')">
        <x-slot:heading>{{ $isSelf ? 'Remove my data' : 'Remove '.$person->name."'s data" }}</x-slot:heading>
        <x-card tone="amber">
            <div class="flex flex-col gap-3 text-sm">
                @if ($removalRequest)
                    <p>{{ $isSelf ? 'Your' : 'The' }} request is number {{ $removalRequest->id }}. @if ($removalRequest->status === 'waiting') It is confirmed; the rest is wiped when the bills are settled and the roll keeping period has passed. @else An officer will deal with it. @endif</p>
                    @if ($mayWithdrawRemoval && in_array($removalRequest->status, ['asked', 'prepared'], true))
                        <form method="POST" action="/removals/{{ $removalRequest->id }}/withdraw" class="flex flex-wrap items-end gap-2">
                            @csrf
                            <x-input name="reason" label="Changed your mind? Say why" required maxlength="200" :error="$errors->first('reason')" />
                            <x-button variant="secondary">Withdraw the request</x-button>
                        </form>
                    @endif
                @else
                    <p>If you ask, two officers of Bend check that nothing stops it and carry it out. Your log-in, phones and notes go at once. Your name, email, address and address for service go when every bill is settled, and once Bend has no duty to keep your roll data. Bend must keep the roll data (who lived and owned here, and when) for some years after you leave the NA Roll. Bills come first: anything you owe is settled before your data goes. It cannot be undone.</p>
                    <form method="POST" action="{{ $isSelf ? '/me/removal' : '/contacts/'.$person->id.'/removal' }}" class="flex flex-wrap items-end gap-3">
                        @csrf
                        <label class="flex items-center gap-2"><input type="checkbox" required> I understand, and I want {{ $isSelf ? 'my' : $person->first_name."'s" }} data removed.</label>
                        <x-button variant="danger">Ask Bend to remove {{ $isSelf ? 'my' : $person->first_name."'s" }} data</x-button>
                    </form>
                @endif
            </div>
        </x-card>
        </x-collapsible-section>

    @if ($looksAfter->isNotEmpty())
        <x-section-heading tone="teal">People you look after</x-section-heading>
        <ul class="mt-2 list-disc pl-5">
            @foreach ($looksAfter as $child)
                <li><a href="/me?person={{ $child->id }}">{{ $child->name }}</a></li>
            @endforeach
        </ul>
    @endif
@endsection
