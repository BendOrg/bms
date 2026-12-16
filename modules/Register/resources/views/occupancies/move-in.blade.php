@extends('layouts.app')
@section('title', 'Moving into '.$household->label)
@section('content')
    <p class="text-sm text-bend-soft"><a href="/register/lots/{{ $household->lot_id }}">Lot {{ $household->lot->lot_no }}</a> › Moving in</p>
    <x-page-heading>Moving into {{ $household->label }}</x-page-heading>

    @if ($settingError)
        <x-flash warn>{{ $settingError }}</x-flash>
    @endif
    @unless ($hasAgreement)
        <x-flash warn>This household has no current Electricity Agreement on file. New residents get the information pack.</x-flash>
    @endunless
    @php $otherErrors = collect($errors->getMessages())->except('lives_elsewhere')->flatten(); @endphp
    @if ($otherErrors->isNotEmpty())
        <x-flash warn>
            <ul class="list-disc pl-5">@foreach ($otherErrors as $message)<li>{{ $message }}</li>@endforeach</ul>
        </x-flash>
    @endif

    <x-card tone="teal" class="max-w-2xl">
        <form method="POST" action="/register/households/{{ $household->id }}/move-in" class="flex flex-col gap-4">
            @csrf
            <x-input label="Who" type="select" name="contact_id" full>
                <option value="">New person (type below)</option>
                @foreach ($people as $person)
                    <option value="{{ $person->id }}" @selected((string) old('contact_id') === (string) $person->id)>{{ $person->last_name }}, {{ $person->first_name }}</option>
                @endforeach
            </x-input>

            <fieldset class="flex flex-col gap-2 rounded-lg border border-bend-line p-3">
                <legend class="px-1 text-sm font-semibold text-bend-teal-dark">Or a new person</legend>
                <div class="flex flex-wrap gap-2">
                    <x-input label="First name" name="first_name" maxlength="100" :value="old('first_name')" />
                    <x-input label="Last name" name="last_name" maxlength="100" :value="old('last_name')" />
                </div>
                <div class="flex flex-wrap gap-2">
                    <x-input label="Email" type="email" name="email" maxlength="255" :value="old('email')" />
                    <x-input label="Phone" name="phone" maxlength="50" :value="old('phone')" />
                </div>
            </fieldset>

            <div class="flex flex-col gap-1">
                <x-input label="Living here as" type="select" name="role" full
                    hx-get="/register/role-help" hx-trigger="change" hx-include="[name='moved_in']" hx-target="#role-help" hx-swap="outerHTML">
                    @foreach ($roles as $key => $label)
                        <option value="{{ $key }}" @selected($selectedRole === $key)>{{ $label }}</option>
                    @endforeach
                </x-input>
                @if ($roleHelp !== null)
                    @include('register::partials.role-help', ['text' => $roleHelp, 'missing' => false])
                @else
                    <span id="role-help"></span>
                @endif
            </div>

            <div class="flex flex-wrap gap-2">
                <x-input label="Moving-in date" type="date" name="moved_in" required :value="old('moved_in', $today)" :max="$latest"
                    hx-get="/register/role-help" hx-trigger="change" hx-include="[name='role']" hx-target="#role-help" hx-swap="outerHTML" />
                <x-input label="Until about (visitors and house-sitters, optional)" type="date" name="expected_until" :value="old('expected_until')" />
            </div>

            @if ($household->agentOn(old('moved_in', $today))?->agent_contact_id === null)
                <x-input label="Managing agent for this household (optional)" type="select" name="household_agency" :error="$errors->first('household_agency')" full>
                    <option value="">None</option>
                    @foreach ($agencies as $agency)
                        <option value="{{ $agency->id }}" @selected((string) old('household_agency') === (string) $agency->id)>{{ $agency->name }}</option>
                    @endforeach
                </x-input>
                <p class="-mt-2 text-sm text-bend-soft">A new agency? Add it on the lot page after the move-in.</p>
            @endif

            @if ($errors->has('lives_elsewhere'))
                {{-- Someone who already has a home: the editor either moves them out of it or stops here. --}}
                <div class="flex flex-col gap-2 rounded-lg border border-bend-amber bg-bend-butter p-3 no-underline">
                    <p>{{ $errors->first('lives_elsewhere') }}</p>
                    <p class="text-sm">Do you want to move them out of there on the moving-in date? That ends their stay in the other household, and the finance team gets a final account for it.</p>
                    <div class="flex gap-2">
                        <x-button name="move_out_elsewhere" value="1">Move them out of there, and save</x-button>
                        <a href="/register/lots/{{ $household->lot_id }}" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-3 py-1.5 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light no-underline">Cancel</a>
                    </div>
                </div>
            @else
            <div class="flex gap-2">
                <x-button>Save</x-button>
                <a href="/register/lots/{{ $household->lot_id }}" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-3 py-1.5 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light no-underline">Cancel</a>
            </div>
            @endif
        </form>
    </x-card>
@endsection
