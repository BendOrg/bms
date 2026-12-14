@extends('layouts.app')
@section('title', 'Lot '.$lot->lot_no)
@section('content')
    @can('view-register')
        <p class="text-sm text-bend-soft"><a href="/register" class="text-bend-teal underline">Residents</a> › Lot {{ $lot->lot_no }}</p>
    @endcan
    <x-page-heading>Lot {{ $lot->lot_no }}</x-page-heading>

    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif
    @if ($errors->any())
        <x-flash warn>
            <ul class="list-disc pl-5">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
        </x-flash>
    @endif

    <div class="flex flex-wrap gap-3">
        <x-tile label="Unit entitlement">{{ $lot->unit_entitlement }}</x-tile>
        <x-tile label="Registered households">{{ $lot->households_count }}</x-tile>
    </div>
    @if ($lot->notes)
        <p class="mt-3 text-sm text-bend-soft">{{ $lot->notes }}</p>
    @endif
    @can('edit-register')
        <p class="mt-3 flex flex-wrap gap-2">
            <a href="/register/lots/{{ $lot->id }}/edit" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-2 py-1 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light">Edit the lot</a>
            <a href="/register/lots/{{ $lot->id }}/owners" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-2 py-1 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light">Change the owner</a>
        </p>
    @endcan
    @if ($ownerControls && $households->isNotEmpty())
        <p class="mt-3 flex flex-wrap gap-2">
            <a href="/my-lots/{{ $lot->id }}/tenants/new" class="inline-flex items-center rounded-lg border border-transparent bg-bend-orange px-3 py-1.5 text-sm font-semibold text-white hover:bg-bend-orange-bright">Move a tenant in</a>
        </p>
    @endif

    <p class="mt-7 mb-3 text-sm print:hidden"><button type="button" data-sections-toggle class="text-bend-teal underline">Open all</button></p>
    @php
        $ownersNow = $owners->filter(fn ($o) => $o->owned_to === null || $o->owned_to->toDateString() > $today)->count();
    @endphp
    <x-collapsible-section tone="orange" id="owners"
        :summary="$ownersNow === 0 ? 'no owner now' : $ownersNow.' '.Str::plural('owner', $ownersNow).' now'">
    <x-slot:heading>Owners</x-slot:heading>
    <x-card tone="orange">
    <x-table>
        <thead><tr><th>Owner</th><th>From</th><th>To</th><th></th></tr></thead>
        <tbody>
            @forelse ($owners as $owner)
                @php
                    $past = $owner->owned_to !== null && $owner->owned_to->toDateString() <= $today;
                @endphp
                <tr @class(['text-bend-soft' => $past]) @if ($past) data-past="true" @endif>
                    <td>
                        @can('see-person', $owner->contact)
                            <a href="/contacts/{{ $owner->contact_id }}" class="text-bend-teal underline">{{ $owner->contact->name }}</a>
                        @else
                            {{ $owner->contact->name }}
                        @endcan
                        @if (Gate::allows('view-register') || $ownerControls)
                            @if ($owner->agency)
                                <br><span class="text-sm text-bend-soft">Agent: @include('register::partials.agency-link', ['agency' => $owner->agency])</span>
                                @unless ($past)
                                    @include('register::lots._agency-edit', ['agency' => $owner->agency, 'id' => "agency-edit-owner-{$owner->id}"])
                                @endunless
                            @endif
                            @if ($changesAgents && ! $past)
                                <br>@include('register::partials.agent-dialog', [
                                    'id' => "owner-agent-{$owner->id}",
                                    'title' => $owner->agency ? 'Change the agent' : 'Add an agent',
                                    'action' => $ownerControls ? "/my-lots/{$lot->id}/lot-owners/{$owner->id}/agent" : "/register/lot-owners/{$owner->id}/agent",
                                    'current' => $owner->agency,
                                ])
                            @endif
                        @endif
                    </td>
                    <td>{{ $owner->owned_from->format('j M Y') }}</td>
                    <td>{{ $owner->owned_to ? $owner->owned_to->format('j M Y') : 'now' }}</td>
                    <td>
                        @if ($owner->owned_to === null)
                            @if ($owner->receives_invoice)
                                <x-badge kind="signed">receives invoices</x-badge>
                            @else
                                @can('edit-register')
                                    <form method="POST" action="/register/lots/{{ $lot->id }}/owners/{{ $owner->id }}/receives-invoice" class="mb-1">
                                        @csrf
                                        <x-button variant="secondary" size="sm">Send the invoices here</x-button>
                                    </form>
                                @endcan
                            @endif
                        @endif
                        {{-- Every owner, past ones too: an earlier period's bill may still go to them. --}}
                        @module('workhours')
                            @can('view-register')
                                @include('register::partials.currency-choice', ['owner' => $owner, 'choices' => $currencyChoices[$owner->id] ?? collect()])
                            @endcan
                        @endmodule
                        @can('edit-register')
                            @if ($owner->owned_to === null)
                                <form method="POST" action="/register/lot-owners/{{ $owner->id }}/end" class="flex flex-wrap items-center gap-1">
                                    @csrf
                                    <input type="date" name="owned_to" value="{{ $today }}" min="{{ $owner->owned_from->toDateString() }}" max="{{ $today }}" required aria-label="Ownership ended on" class="rounded-lg border border-bend-line bg-white px-2 py-1 text-sm">
                                    <x-button variant="secondary" size="sm">Ownership ended</x-button>
                                </form>
                            @endif
                            @include('register::partials.withdraw', ['action' => "/register/lot-owners/{$owner->id}/withdraw", 'what' => 'this ownership'])
                        @endcan
                    </td>
                </tr>
            @empty
                <tr><td colspan="4" class="text-bend-soft">No owner on record.</td></tr>
            @endforelse
        </tbody>
    </x-table>
    </x-card>
    </x-collapsible-section>

    @foreach ($households as $household)
        @php
            // For each policy the bill recipient owes a signature of, whether the version in force is signed.
            $payer = $household->occupancies->first(fn ($o) => $o->receives_bills && $o->isCurrentHome());
            $owed = \Modules\Register\Register\PolicySignatures::statusFor($household, $today);
            $recorded = \Modules\Register\Models\PolicySignature::current()->where('household_id', $household->id)
                ->with(['contact', 'version.policy'])->orderByDesc('signed_on')->orderByDesc('id')->get();
            $infoPack = $household->electricityAgreements->whereNotNull('info_pack_given_on')->sortByDesc(fn ($r) => [$r->info_pack_given_on->toDateString(), $r->id])->first();
            $occupancies = $household->occupancies
                ->sortBy(fn ($o) => [$o->moved_out !== null && $o->moved_out->toDateString() <= $today ? 1 : 0, $o->moved_in->toDateString(), $o->id])
                ->values();
            $livingNow = $occupancies->filter(fn ($o) => $o->moved_in->toDateString() <= $today
                && ($o->moved_out === null || $o->moved_out->toDateString() > $today))->count();
            $tone = ['teal', 'leaf'][$loop->index % 2];
        @endphp
        <x-collapsible-section :tone="$tone" id="household-{{ $household->id }}"
            :summary="$livingNow === 0 ? 'nobody living here' : $livingNow.' living here'">
        <x-slot:heading>Household {{ $household->label }}</x-slot:heading>
        <x-card :tone="$tone">
        <p class="mb-2 flex flex-wrap items-center gap-2">
            @if ($household->pays_electricity)<x-badge>pays electricity</x-badge>@endif
            @module('workhours')
                @if ($household->does_work_hours)<x-badge>does work hours</x-badge>@endif
            @endmodule
            @foreach ($owed as $entry)
                @if ($entry['signature'])
                    <x-badge kind="signed">{{ $entry['policy']->title }} v{{ $entry['version']->number }}, signed by {{ $entry['payer']->contact->name }} {{ $entry['signature']->signed_on->format('j M Y') }}</x-badge>
                @elseif ($entry['payer'])
                    <x-badge kind="warn">no {{ $entry['policy']->title }} signed by {{ $entry['payer']->contact->name }}</x-badge>
                @else
                    <x-badge kind="warn">no {{ $entry['policy']->title }}: nobody receives the bills</x-badge>
                @endif
            @endforeach
            @can('edit-register')
                <a href="/register/households/{{ $household->id }}/edit" class="text-sm text-bend-teal underline">Edit the household</a>
            @endcan
        </p>

        @php
            $agentNow = $household->agentOn($today);
        @endphp
        @if ($seesAgents)
            <div class="mb-2 text-sm">
                @if ($agentNow?->agency)
                    Managing agent: @include('register::partials.agency-link', ['agency' => $agentNow->agency]) (since {{ $agentNow->applies_from->format('j M Y') }})
                    @include('register::lots._agency-edit', ['agency' => $agentNow->agency, 'id' => "agency-edit-household-{$household->id}"])
                @else
                    <span class="text-bend-soft">No managing agent</span>
                @endif
            </div>
        @endif
        @if ($seesAgents && $changesAgents)
            @include('register::partials.agent-dialog', [
                'id' => "household-agent-{$household->id}",
                'title' => $agentNow?->agency ? 'Change the managing agent' : 'Add a managing agent',
                'action' => $ownerControls ? "/my-lots/{$lot->id}/households/{$household->id}/managing-agent" : "/register/households/{$household->id}/managing-agent",
                'current' => $agentNow?->agency,
                'date' => $today,
            ])
            @if ($agentNow !== null)
                @include('register::partials.withdraw', [
                    'action' => Gate::allows('edit-register') ? "/register/household-agents/{$agentNow->id}/withdraw" : "/my-lots/{$lot->id}/household-agents/{$agentNow->id}/withdraw",
                    'what' => 'the managing agent record from '.$agentNow->applies_from->format('j M Y'),
                ])
            @endif
            @foreach ($household->agents->filter(fn ($a) => $a->applies_from->toDateString() > $today)->sortBy('applies_from') as $future)
                <p class="mb-1 text-sm text-bend-soft">From {{ $future->applies_from->format('j M Y') }}: @if ($future->agency)@include('register::partials.agency-link', ['agency' => $future->agency])@else no managing agent @endif</p>
                @include('register::partials.withdraw', [
                    'action' => Gate::allows('edit-register') ? "/register/household-agents/{$future->id}/withdraw" : "/my-lots/{$lot->id}/household-agents/{$future->id}/withdraw",
                    'what' => 'the managing agent record from '.$future->applies_from->format('j M Y'),
                ])
            @endforeach
        @endif

        <x-table>
            <thead><tr><th>Name</th><th>As</th><th>Moved in</th><th>Moved out</th><th></th></tr></thead>
            <tbody>
                @forelse ($occupancies as $occupancy)
                    @php
                        $past = $occupancy->moved_out !== null && $occupancy->moved_out->toDateString() <= $today;
                        $upcoming = ! $past && $occupancy->moved_in->toDateString() > $today;
                    @endphp
                    <tr @class(['text-bend-soft' => $past]) @if ($past) data-past="true" @endif>
                        <td>
                            @can('see-person', $occupancy->contact)
                                <a href="/contacts/{{ $occupancy->contact_id }}" class="text-bend-teal underline">{{ $occupancy->contact->name }}</a>
                            @else
                                {{ $occupancy->contact->name }}
                            @endcan
                            @if (in_array($occupancy->contact_id, $lookedAfter, true))<x-badge>looked after</x-badge>@endif
                        </td>
                        <td>
                            {{ \Modules\Register\Models\Occupancy::ROLES[$occupancy->role] }}
                            @if (! $past && isset($roleHelp[$occupancy->role]))
                                <span class="ml-0.5 inline-flex size-5 cursor-help items-center justify-center rounded-full bg-bend-teal-light text-xs font-semibold italic text-bend-teal-dark" tabindex="0" role="img" title="{{ $roleHelp[$occupancy->role] }}" aria-label="{{ $roleHelp[$occupancy->role] }}">i</span>
                                @if ($owing !== null && ! in_array($occupancy->role, $owing, true))
                                    <br><span class="text-sm text-bend-soft">no work hours</span>
                                @endif
                            @endif
                        </td>
                        <td>{{ $occupancy->moved_in->format('j M Y') }}</td>
                        <td>
                            @if ($past)
                                {{ $occupancy->moved_out->format('j M Y') }}
                            @elseif ($upcoming)
                                <x-badge kind="warn">moves in {{ $occupancy->moved_in->format('j M Y') }}</x-badge>
                            @elseif ($occupancy->expected_until)
                                <x-badge kind="warn">until about {{ $occupancy->expected_until->format('j M Y') }}</x-badge>
                            @else
                                <x-badge kind="signed">living here</x-badge>
                            @endif
                        </td>
                        <td class="text-right">
                            @if ($occupancy->receives_bills && $occupancy->isCurrentHome())
                                <x-badge kind="signed">receives household bills</x-badge>
                            @elseif ($occupancy->isCurrentHome())
                                @can('edit-register')
                                    <form method="POST" action="/register/occupancies/{{ $occupancy->id }}/receives-bills" class="mb-1 inline">
                                        @csrf
                                        <x-button variant="secondary" size="sm">Send the bills here</x-button>
                                    </form>
                                @endcan
                            @endif
                            @can('edit-register')
                                @if (! $past && $occupancy->moved_out === null)
                                    <a href="/register/occupancies/{{ $occupancy->id }}/move-out" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-2 py-1 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light">Moving out</a>
                                @endif
                                @include('register::partials.withdraw', ['action' => "/register/occupancies/{$occupancy->id}/withdraw", 'what' => 'this entry for '.$occupancy->contact->name])
                            @endcan
                            @if ($ownerControls && $occupancy->role === 'tenant')
                                {{-- The owner's own controls, for the tenant stays on their lot. --}}
                                @if (! $past && $occupancy->moved_out === null && ! $upcoming)
                                    <a href="/my-lots/{{ $lot->id }}/stays/{{ $occupancy->id }}/move-out" class="inline-flex items-center rounded-lg border border-bend-teal bg-white px-2 py-1 text-sm font-semibold text-bend-teal hover:bg-bend-teal-light">Move out</a>
                                @endif
                                @if (in_array($occupancy->id, $ownerWithdrawable, true))
                                    @include('register::partials.withdraw', ['action' => "/my-lots/{$lot->id}/stays/{$occupancy->id}/withdraw", 'what' => 'this entry for '.$occupancy->contact->name])
                                @endif
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="text-bend-soft">Nobody has lived here yet.</td></tr>
                @endforelse
            </tbody>
        </x-table>

        @can('record-signatures')
            @if ($recorded->isNotEmpty())
                <ul class="mt-3 flex flex-col gap-1 text-sm">
                    @foreach ($recorded as $signature)
                        <li class="flex flex-wrap items-center gap-2">
                            <span>{{ $signature->version->policy->title }} v{{ $signature->version->number }}, signed by {{ $signature->contact->name }} {{ $signature->signed_on->format('j M Y') }}</span>
                            @include('register::partials.withdraw', ['action' => "/register/signatures/{$signature->id}/withdraw", 'what' => $signature->version->policy->title.' v'.$signature->version->number])
                        </li>
                    @endforeach
                </ul>
            @endif
        @endcan
        @can('edit-register')
            @if ($infoPack)
                <p class="mt-3 flex flex-wrap items-center gap-2 text-sm">
                    <span>Info pack given {{ $infoPack->info_pack_given_on->format('j M Y') }}.</span>
                    @include('register::partials.withdraw', ['action' => "/register/info-packs/{$infoPack->id}/withdraw", 'what' => 'the info pack date'])
                </p>
            @endif
            <div class="mt-3 flex flex-wrap items-start gap-3">
                <a href="/register/households/{{ $household->id }}/move-in" class="inline-flex items-center rounded-lg border border-transparent bg-bend-orange px-3 py-1.5 text-sm font-semibold text-white hover:bg-bend-orange-bright">Someone is moving in</a>
                @can('record-signatures')
                    @php($signable = \Modules\Core\Models\PolicyVersion::query()->with('policy')->where('status', 'accepted')
                        ->whereIn('policy_id', \Modules\Core\Models\Policy::query()->where('signed_by', 'invoice_recipients')->select('id'))
                        ->get()->sortBy(fn ($v) => [$v->policy->title, -$v->number]))
                    <details class="rounded-lg border border-bend-line bg-white px-3 py-1.5 text-sm">
                        <summary class="cursor-pointer font-semibold text-bend-teal">Record a signature</summary>
                        @if ($signable->isEmpty())
                            <p class="mt-2 text-sm text-bend-soft">There is no accepted version of the Electricity Agreement to sign yet.
                                An officer enters it under @can('see-policies')<a href="/policies" class="text-bend-teal underline">Policies</a>@else Policies @endcan.</p>
                        @else
                        <form method="POST" action="/register/households/{{ $household->id }}/signatures" class="mt-2 flex flex-wrap items-end gap-2">
                            @csrf
                            <p class="w-full text-sm text-bend-soft">{{ $payer ? 'Signed by '.$payer->contact->name.', who receives the household bills.' : 'Nobody here receives the household bills yet, so nobody can sign.' }}</p>
                            <x-input label="Version signed" type="select" name="policy_version_id" required>
                                @foreach ($signable as $version)
                                    <option value="{{ $version->id }}">{{ $version->policy->title }} v{{ $version->number }}, in effect from {{ $version->in_effect_from->format('j M Y') }}</option>
                                @endforeach
                            </x-input>
                            <x-input label="Signed on" type="date" name="signed_on" required />
                            <x-button size="sm">Record</x-button>
                        </form>
                        @endif
                    </details>
                @endcan
                <details class="rounded-lg border border-bend-line bg-white px-3 py-1.5 text-sm">
                    <summary class="cursor-pointer font-semibold text-bend-teal">Info pack given</summary>
                    <form method="POST" action="/register/households/{{ $household->id }}/info-pack" class="mt-2 flex flex-wrap items-end gap-2">
                        @csrf
                        <x-input label="Info pack given on" type="date" name="info_pack_given_on" required />
                        <x-button size="sm">Record</x-button>
                    </form>
                </details>
            </div>
        @endcan
        </x-card>
        </x-collapsible-section>
    @endforeach

    @can('edit-register')
        <x-collapsible-section tone="amber" id="add-household">
        <x-slot:heading>Add a household</x-slot:heading>
        <x-card tone="amber" class="max-w-2xl">
            <form method="POST" action="/register/lots/{{ $lot->id }}/households" class="flex flex-wrap items-end gap-3">
                @csrf
                <x-input label="Label (such as 4a)" name="label" required maxlength="60" />
                <input type="hidden" name="pays_electricity" value="0">
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="pays_electricity" value="1" checked> Pays electricity</label>
                @module('workhours')
                    <input type="hidden" name="does_work_hours" value="0">
                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="does_work_hours" value="1" checked> Does work hours</label>
                @endmodule
                <x-button>Add</x-button>
            </form>
        </x-card>
        </x-collapsible-section>
    @endcan
@endsection
