@extends('layouts.app')
@section('title', 'A tenant is moving in')
@section('content')
    <p class="text-sm text-bend-soft"><a href="/register/lots/{{ $lot->id }}" class="text-bend-teal underline">Lot {{ $lot->lot_no }}</a> › A tenant is moving in</p>
    <x-page-heading>A tenant is moving in</x-page-heading>

    @if ($settingError)
        <x-flash warn>{{ $settingError }}</x-flash>
    @endif
    @if ($formErrors !== [])
        <x-flash warn>
            <ul class="list-disc pl-5">@foreach ($formErrors as $message)<li>{{ $message }}</li>@endforeach</ul>
        </x-flash>
    @endif

    <x-card tone="teal" class="max-w-2xl">
        {{-- The email rides along unchanged; BMS looks it up again when this is saved. --}}
        <form method="POST" action="/my-lots/{{ $lot->id }}/tenants" class="flex flex-col gap-4">
            @csrf
            <input type="hidden" name="email" value="{{ $email }}">
            <p class="text-sm">Email: <strong>{{ $email }}</strong>. <a href="/my-lots/{{ $lot->id }}/tenants/new" class="text-bend-teal underline">Use another email</a></p>

            @if ($person !== null)
                <div class="flex flex-col gap-1 rounded-lg border border-bend-line p-3 text-sm">
                    <p><x-badge>Already in BMS</x-badge></p>
                    <p><strong>{{ $person['name'] }}</strong></p>
                    <p>Address for service: {{ $person['address'] ?: 'No address for service given' }}</p>
                </div>
            @else
                <fieldset class="flex flex-col gap-2 rounded-lg border border-bend-line p-3">
                    <legend class="px-1 text-sm font-semibold text-bend-teal-dark">The tenant</legend>
                    <div class="flex flex-wrap gap-2">
                        <x-input label="First name" name="first_name" required maxlength="100" :value="$input['first_name'] ?? ''" />
                        <x-input label="Last name" name="last_name" required maxlength="100" :value="$input['last_name'] ?? ''" />
                    </div>
                    <x-input label="Address for service (optional)" type="textarea" name="address_for_service" rows="2" maxlength="500" full>{{ $input['address_for_service'] ?? '' }}</x-input>
                </fieldset>
            @endif

            @if ($households->count() > 1)
                <x-input label="Household" type="select" name="household_id" required full>
                    <option value="">Choose the household</option>
                    @foreach ($households as $household)
                        <option value="{{ $household->id }}" @selected((string) ($input['household_id'] ?? '') === (string) $household->id)>{{ $household->label }}</option>
                    @endforeach
                </x-input>
            @else
                <p class="text-sm">Moving into household {{ $households->first()->label }}, as a tenant.</p>
            @endif

            @if ($roleHelp !== null)
                @include('register::partials.role-help', ['text' => $roleHelp, 'missing' => false])
            @endif

            <div class="flex flex-wrap gap-2">
                <x-input label="Moving-in date" type="date" name="moved_in" required :value="$input['moved_in'] ?? $today" :max="$latest" />
                <x-input label="Lease ends about (optional)" type="date" name="expected_until" :value="$input['expected_until'] ?? ''" />
            </div>

            @if ($households->contains(fn ($h) => $h->agentOn($today)?->agent_contact_id === null))
                <x-input label="Managing agent for this household (optional)" type="select" name="household_agency" full>
                    <option value="">None</option>
                    @foreach ($agencies as $agency)
                        <option value="{{ $agency->id }}" @selected((string) ($input['household_agency'] ?? '') === (string) $agency->id)>{{ $agency->name }}</option>
                    @endforeach
                </x-input>
                <p class="-mt-2 text-sm text-bend-soft">A new agency? Add it on the lot page after the move-in.</p>
            @endif

            <div class="flex gap-2">
                <x-button>Save</x-button>
                <a href="/register/lots/{{ $lot->id }}" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-3 py-1.5 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light">Cancel</a>
            </div>
        </form>
    </x-card>
@endsection
