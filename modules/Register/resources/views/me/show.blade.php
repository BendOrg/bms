@extends('layouts.app')
@section('title', 'My details')
@section('content')
    <x-page-heading>{{ $isSelf ? 'My details' : $person->name }}</x-page-heading>


    @php $action = $isSelf ? '' : '?person='.$person->id; @endphp
    @if (! $isSelf)
        <x-help class="mb-2">You look after {{ $person->name }}.</x-help>
        <p class="mb-4"><x-back-link :href="route('register.me', [], false)">Back to my details</x-back-link></p>
    @endif

    <div class="grid items-start gap-4 md:grid-cols-2">
        <x-card tone="teal">
            @if ($readOnly)
                {{-- The auditor reads and never changes anything, their own details included. --}}
                <div class="flex flex-col gap-4">
                    <x-section-heading tone="orange">{{ $isSelf ? 'About you' : 'About '.$person->name }}</x-section-heading>
                    <dl class="grid grid-cols-label gap-x-3 gap-y-1">
                        <dt class="text-muted">Name</dt><dd>{{ $person->name }}</dd>
                        <dt class="text-muted">Email</dt><dd>{{ $email ?? 'none' }}</dd>
                        <dt class="text-muted">Phone</dt><dd>{{ $person->phone ?? 'none' }}</dd>
                        <dt class="text-muted">Mobile</dt><dd>{{ $person->mobile ?? 'none' }}</dd>
                        <dt class="text-muted">Postal address</dt><dd>{{ $person->address ?? 'none' }}</dd>
                        <dt class="text-muted">Address for service</dt><dd>{{ $person->address_for_service ?? 'none' }}</dd>
                    </dl>
                    <x-help>You can read your details but not change them. If a detail is wrong, ask whoever keeps the register, in person or by email.</x-help>
                </div>
            @else
            <form method="POST" action="{{ route('register.me.update', [], false) }}{{ $action }}" class="flex flex-col gap-4">
                @csrf
                @method('PATCH')
                <x-section-heading tone="orange">{{ $isSelf ? 'About you' : 'About '.$person->name }}</x-section-heading>
                <div class="flex flex-wrap gap-2">
                    <x-field label="First name" :autocomplete="$isSelf ? 'given-name' : 'off'" name="first_name" required maxlength="100" :value="$person->first_name" />
                    <x-field label="Last name" :autocomplete="$isSelf ? 'family-name' : 'off'" name="last_name" required maxlength="100" :value="$person->last_name" />
                </div>
                @unless ($emailEditable)
                    <dl class="grid grid-cols-label gap-x-3 gap-y-1">
                        <dt class="text-muted">Email</dt><dd>{{ $email }}</dd>
                    </dl>
                    @if ($isSelf)
                        <x-help>Your email is also your log-in. <a href="{{ route('core.me.email', [], false) }}">Change your log-in email</a></x-help>
                    @else
                        <x-help>{{ $person->first_name }}'s email is also their log-in, so {{ $person->first_name }} or a system admin changes it.</x-help>
                    @endif
                @endunless
                <div class="flex flex-wrap gap-2">
                    @if ($emailEditable)
                        <x-field label="Email" :autocomplete="$isSelf ? 'email' : 'off'" type="email" name="email" maxlength="255" :value="$email" />
                    @endif
                    <x-field label="Phone" optional :autocomplete="$isSelf ? 'tel' : 'off'" type="tel" name="phone" maxlength="50" :value="$person->phone" />
                    <x-field label="Mobile" optional :autocomplete="$isSelf ? 'tel' : 'off'" type="tel" name="mobile" maxlength="50" :value="$person->mobile" />
                </div>
                <x-field label="Postal address (if not living at Bend)" :autocomplete="$isSelf ? 'street-address' : 'off'" name="address" maxlength="500" full :value="$person->address" />
                <x-field label="Address for service (optional)" autocomplete="off" name="address_for_service" maxlength="500" full :value="$person->address_for_service" />
                <x-help>Where Bend sends formal notices, if not your postal address.</x-help>
                @if ($isSelf)
                    <x-help>Only you, the people who look after you and those who keep the contacts see your phone and email. Your email is also what you log in with.</x-help>
                @else
                    <x-help>Only {{ $person->first_name }}, the people who look after {{ $person->first_name }} (you among them) and those who keep the contacts see {{ $person->first_name }}'s phone and email.</x-help>
                @endif

                <div><x-button>Save</x-button></div>
            </form>
            @endif
        </x-card>

        <div class="flex flex-col gap-4">
        @if ($showGroups)
            {{-- Its buttons are forms of their own, so it cannot sit inside the details form. --}}
            <x-card tone="teal">
                <x-section-heading tone="orange">{{ $isSelf ? "Groups you're part of" : 'Groups '.$person->name.' is part of' }}</x-section-heading>
                @if ($readOnly)
                    <ul class="mt-2 list-disc pl-5 text-sm">
                        @forelse ($groups->whereIn('id', $memberOf) as $group)
                            <li>{{ $group->label() }}</li>
                        @empty
                            <li class="list-none text-muted">None.</li>
                        @endforelse
                    </ul>
                @else
                    @include('groups::partials.my-groups', ['groups' => $groups, 'memberships' => $memberships, 'roleGroups' => $roleGroups, 'person' => $person, 'isSelf' => $isSelf])
                @endif
            </x-card>
        @endif

        <x-card tone="amber">
            <x-section-heading tone="orange">{{ $isSelf ? 'Where you live' : 'Where '.$person->name.' lives' }}</x-section-heading>
            @if ($recordsStays)
                <div class="mt-3 flex flex-wrap gap-2">
                    <x-dialog id="record-stay" title="Staying at another house for a while?" trigger="Record a stay" button>
                        <form method="POST" action="{{ route('register.me.stays.store', [], false) }}" class="flex flex-col gap-3">
                            @csrf
                            <input type="hidden" name="dialog" value="record-stay">
                            <x-help>As a visitor, a house-sitter or something else. Your own home is not changed here. Whoever keeps the register sees each stay recorded here. To see that lot's page, ask its owner or whoever keeps the register to record your stay.</x-help>
                            <x-field type="select" label="Which house?" name="household_id" required full :returned="old('dialog') === 'record-stay'">
                                <option value="">Choose a house</option>
                                @foreach ($stayHouseholds as $household)
                                    <option value="{{ $household->id }}" @selected(old('dialog') === 'record-stay' && (int) old('household_id') === $household->id)>Lot {{ $household->lot->lot_no }}, {{ $household->label }}</option>
                                @endforeach
                            </x-field>
                            <x-field type="select" label="How are you staying?" name="role" required full :returned="old('dialog') === 'record-stay'">
                                @foreach ($stayRoles as $role => $roleLabel)
                                    <option value="{{ $role }}" @selected((old('dialog') === 'record-stay' ? old('role') : 'house_sitter') === $role)>{{ $roleLabel }}</option>
                                @endforeach
                            </x-field>
                            <x-field type="date" label="Until about" name="expected_until" required full :returned="old('dialog') === 'record-stay'" />
                            <x-form-actions>
                                <x-button size="sm">Record my stay</x-button>
                                <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                            </x-form-actions>
                        </form>
                    </x-dialog>
                </div>
            @endif
            <ul class="my-3 flex flex-col gap-2">
                @forelse ($homes as $home)
                    <li>
                        @if ($seesRegister)<a href="{{ route('register.lots.show', $home['occupancy']->household->lot_id, false) }}">Lot {{ $home['occupancy']->household->lot->lot_no }}, {{ $home['occupancy']->household->label }}</a>@else<b>Lot {{ $home['occupancy']->household->lot->lot_no }}, {{ $home['occupancy']->household->label }}</b>@endif:
                        {{ $home['occupancy']->roleLabel() }}
                        @pageSlot('register.me.home', ['occupancy' => $home['record']])
                        @if ($home['occupancy']->expected_until)<x-help as="span" class="block">Staying until about @date($home['occupancy']->expected_until)</x-help>@endif
                        @if ($recordsStays && $stays->contains('id', $home['occupancy']->id))
                            <form method="POST" action="{{ route('register.me.stays.leave', $home['occupancy']->id, false) }}" class="mt-1">
                                @csrf
                                <x-button variant="secondary" size="sm">I've left</x-button>
                            </form>
                        @endif
                    </li>
                @empty
                    <li class="text-muted">Not linked to a house yet.</li>
                @endforelse
            </ul>
            @if ($isSelf)
                <x-help class="mb-3">If this is not right, ask whoever keeps the register, in person or by email. Changing how you live in your own home is their job.</x-help>
            @else
                <x-help class="mb-3">If this is not right, ask whoever keeps the register, in person or by email. They change where {{ $person->first_name }} lives.</x-help>
            @endif

        </x-card>
        </div>
    </div>

    {{-- Every lot the person lives on or owns, once a page of its own called "Where I live" (#474). --}}
    @foreach ($lots as $own)
        <section id="lot-{{ $own['lot']->id }}" class="mt-8">
            <x-section-heading tone="teal">Lot {{ $own['lot']->lot_no }}</x-section-heading>
            <x-help class="mb-3">@if ($own['livesOn'] && $own['owns']) You live here and own this lot. @elseif ($own['livesOn']) You live here. @elseif ($own['owns']) You own this lot. @elseif ($own['staysAt']) You are staying here. @endif</x-help>
            @include('register::lots._body', [...$own, 'level' => 3])
        </section>
    @endforeach

    {{-- Two-step log-in is for the person themself; a carer never sets it up for someone else. --}}
    @if ($isSelf)
        @include('core::two-step._my-details')
    @endif

    {{-- Anyone may ask for their own data to go, the read-only auditor included. --}}
        <x-collapsible-section tone="amber" id="removal" class="mt-4" :open="$errors->has('removal') || ($errors->has('reason') && old('dialog') === 'withdraw-removal-request')">
        <x-slot:heading>{{ $isSelf ? 'Remove my data' : 'Remove '.$person->name."'s data" }}</x-slot:heading>
        <x-card tone="amber">
            <div class="flex flex-col gap-3 text-sm">
                @if ($removalRequest)
                    <p>{{ $isSelf ? 'Your' : 'The' }} request is number {{ $removalRequest->id }}. @if ($removalRequest->status === 'waiting') It is confirmed. {{ $isSelf ? 'Your' : 'Their' }} name, email and addresses go once all bills are paid and Bend no longer has to keep them. @else An officer will deal with it. @endif</p>
                    @if ($mayWithdrawRemoval && in_array($removalRequest->status, ['asked', 'prepared'], true))
                        <div>
                            <x-dialog id="withdraw-removal-request" title="Withdraw the request" trigger="Withdraw the request" button>
                                <form method="POST" action="{{ route('core.removals.withdraw', $removalRequest->id, false) }}" class="flex flex-col gap-3">
                                    @csrf
                                    <input type="hidden" name="dialog" value="withdraw-removal-request">
                                    <x-field name="reason" personal-note label="Changed your mind? Say why" required maxlength="200" full :old="false" :returned="old('dialog') === 'withdraw-removal-request'" />
                                    <x-form-actions>
                                        <x-button variant="danger" size="sm">Withdraw the request</x-button>
                                        <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                                    </x-form-actions>
                                </form>
                            </x-dialog>
                        </div>
                    @endif
                @else
                    @if ($isSelf)
                        <p>You can ask Bend to remove the personal data it holds about you. Two officers check your request first. They can go ahead once you no longer live here and have handed over any role you hold, such as convenor of a group or the person who gets the bills.</p>
                        <p>Your data then goes in two steps:</p>
                        <ol class="list-decimal pl-5">
                            <li><b>Straight away:</b> your log-in, your phone numbers, and any notes, photos or scans Bend holds about you.</li>
                            <li><b>Later:</b> your name, email and addresses. Bend keeps these until all your bills are paid. If you owned or rented a home here, it also has to keep them for some years after you leave.</li>
                        </ol>
                        <p>The hours you worked still count, without your name. Bills already made out to you keep it.</p>
                        <p>You can change your mind until the officers confirm the request. After that it cannot be undone.</p>
                    @else
                        <p>You can ask Bend to remove the personal data it holds about {{ $person->first_name }}. Two officers check the request first. They can go ahead once {{ $person->first_name }} no longer lives here and has handed over any role they hold, such as convenor of a group or the person who gets the bills.</p>
                        <p>The data then goes in two steps:</p>
                        <ol class="list-decimal pl-5">
                            <li><b>Straight away:</b> their log-in, their phone numbers, and any notes, photos or scans Bend holds about them.</li>
                            <li><b>Later:</b> their name, email and addresses. Bend keeps these until all their bills are paid. If they owned or rented a home here, it also has to keep them for some years after they leave.</li>
                        </ol>
                        <p>The hours they worked still count, without their name. Bills already made out to them keep it.</p>
                        <p>The request can be withdrawn until the officers confirm it. After that it cannot be undone.</p>
                    @endif
                    <div>
                        <x-dialog id="ask-removal" title="Ask Bend to remove {{ $isSelf ? 'my' : 'their' }} data" trigger="Ask for removal" button>
                            <form method="POST" action="{{ $isSelf ? route('core.removals.ask-self', [], false) : route('core.removals.ask-for', $person->id, false) }}" class="flex flex-col gap-3">
                                @csrf
                                <input type="hidden" name="dialog" value="ask-removal">
                                <x-checkbox required>I understand, and I want {{ $isSelf ? 'my' : $person->first_name."'s" }} data removed.</x-checkbox>
                                <x-form-actions>
                                    <x-button variant="danger" size="sm">Ask Bend to remove {{ $isSelf ? 'my' : $person->first_name."'s" }} data</x-button>
                                    <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                                </x-form-actions>
                            </form>
                        </x-dialog>
                    </div>
                @endif
            </div>
        </x-card>
        </x-collapsible-section>

    @if ($looksAfter->isNotEmpty())
        <x-section-heading tone="teal">People you look after</x-section-heading>
        <ul class="mt-2 list-disc pl-5">
            @foreach ($looksAfter as $child)
                <li><a href="{{ route('register.me', [], false) }}?person={{ $child->id }}">{{ $child->name }}</a></li>
            @endforeach
        </ul>
    @endif
@endsection
