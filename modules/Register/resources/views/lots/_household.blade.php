{{-- What sits inside a household's fold on the lot page: a fact sheet, then the people as folded cards, then the
     one main action. Needs $household and the lot page's variables. --}}
@php
    // For each policy the bill recipient owes a signature of, whether the version in force is signed.
    $payer = $household->occupancies->first(fn ($o) => $o->receives_bills && $o->isCurrentHome());
    $owed = $owedByHousehold[$household->id] ?? [];
    $recorded = $recordedByHousehold->get($household->id, collect());
    $infoPack = $household->electricityAgreements->whereNotNull('info_pack_given_on')->sortByDesc(fn ($r) => [$r->info_pack_given_on->toDateString(), $r->id])->first();
    $occupancies = $household->occupancies
        ->sortBy(fn ($o) => [$o->moved_out !== null && $o->moved_out->toDateString() <= $today ? 1 : 0, $o->moved_in->toDateString(), $o->id])
        ->values();
    $agentNow = $household->agentOn($today);
    $agentFuture = $household->agents->filter(fn ($a) => $a->applies_from->toDateString() > $today)->sortBy('applies_from');
    $withdrawAgent = fn ($record) => Gate::allows('edit-register') ? route('register.household-agents.withdraw', $record->id, false) : route('register.my-lots.household-agents.withdraw', ['lot' => $lot->id, 'agent' => $record->id], false);
    // An officer withdraws any record; an owner only one that began during their ownership (#183).
    $mayWithdrawAgent = fn ($record) => Gate::allows('edit-register') || in_array($record->id, $ownerWithdrawableAgents ?? [], true);
@endphp

<dl class="divide-y divide-bend-line">
    <x-fact label="Household">
        {{ $household->pays_electricity ? 'Pays electricity' : 'Pays no electricity' }}
        @can('edit-register')
            <x-slot:actions>
                <a href="{{ route('register.households.edit', $household->id, false) }}" class="text-sm">Edit the household</a>
            </x-slot:actions>
        @endcan
    </x-fact>

    {{-- Other modules' facts about the household (Work hours: this period's hours). --}}
    @pageSlot('register.lot.household', ['lot' => $lot, 'household' => $household])

    @foreach ($owed as $entry)
        <x-fact :label="$entry['policy']->title">
            @if ($entry['signature'])
                <x-badge kind="signed">v{{ $entry['version']->number }} signed</x-badge>
                <span class="text-sm">by {{ $entry['payer']->contact->name }}, @date($entry['signature']->signed_on)</span>
            @elseif ($entry['payer'])
                <x-badge kind="warn">not signed</x-badge>
                <span class="text-sm text-bend-soft">{{ $entry['payer']->contact->name }} receives the bills and has not signed v{{ $entry['version']->number }}</span>
            @else
                <x-badge kind="warn">not signed</x-badge>
                <span class="text-sm text-bend-soft">Nobody receives the bills</span>
            @endif
        </x-fact>
    @endforeach

    @can('record-signatures')
        @php($signDialog = "signature-{$household->id}")
        <x-fact label="Signatures recorded">
            @forelse ($recorded as $signature)
                <span class="flex flex-wrap items-center gap-2 text-sm">
                    {{ $signature->version->policy->title }} v{{ $signature->version->number }}, signed by {{ $signature->contact->name }} @date($signature->signed_on)
                    @include('register::partials.withdraw', ['action' => route('register.signatures.withdraw', $signature->id, false), 'what' => $signature->version->policy->title.' v'.$signature->version->number])
                </span>
            @empty
                <span class="text-bend-soft">None</span>
            @endforelse
            <x-slot:actions>
                <x-dialog :id="$signDialog" title="Record a signature">
                    @if ($signable->isEmpty())
                        <p class="text-sm text-bend-soft">There is no accepted version of the Electricity Agreement to sign yet.
                            An officer enters it under @can('see-policies')<a href="{{ route('core.policies.index', [], false) }}">Policies</a>@else Policies @endcan.</p>
                        <x-button type="button" variant="secondary" size="sm" data-dialog-close class="mt-3">Close</x-button>
                    @else
                        <form method="POST" action="{{ route('register.households.signatures.store', $household->id, false) }}" class="flex flex-col gap-3">
                            @csrf
                            <input type="hidden" name="dialog" value="{{ $signDialog }}">
                            <p class="text-sm text-bend-soft">{{ $payer ? 'Signed by '.$payer->contact->name.', who receives the household bills.' : 'Nobody here receives the household bills yet, so nobody can sign.' }}</p>
                            <x-field label="Version signed" type="select" name="policy_version_id" required full :error="null">
                                @foreach ($signable as $version)
                                    <option value="{{ $version->id }}">{{ $version->policy->title }} v{{ $version->number }}, in effect from @date($version->in_effect_from)</option>
                                @endforeach
                            </x-field>
                            <x-field label="Signed on" type="date" name="signed_on" required :error="null" :old="false" />
                            <div class="flex gap-2">
                                <x-button size="sm">Record</x-button>
                                <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                            </div>
                        </form>
                    @endif
                </x-dialog>
            </x-slot:actions>
        </x-fact>
    @endcan

    @if ($seesAgents)
        <x-fact label="Managing agent">
            @if ($agentNow?->agency)
                @include('register::partials.agency-link', ['agency' => $agentNow->agency])
                <span class="text-sm text-bend-soft">since @date($agentNow->applies_from)</span>
            @else
                <span class="text-bend-soft">No managing agent</span>
            @endif
            @if ($changesAgents && $agentNow !== null && $mayWithdrawAgent($agentNow))
                <span class="block">@include('register::partials.withdraw', ['action' => $withdrawAgent($agentNow), 'what' => 'the managing agent record from '.\Modules\Core\Pages\Format::date($agentNow->applies_from)])</span>
            @endif
            @foreach ($agentFuture as $future)
                <span class="mt-1 block text-sm text-bend-soft">From @date($future->applies_from): @if ($future->agency)@include('register::partials.agency-link', ['agency' => $future->agency])@else no managing agent @endif</span>
                @if ($changesAgents && $mayWithdrawAgent($future))
                    @include('register::partials.withdraw', ['action' => $withdrawAgent($future), 'what' => 'the managing agent record from '.\Modules\Core\Pages\Format::date($future->applies_from)])
                @endif
            @endforeach
            @if ($changesAgents || $agentNow?->agency)
                <x-slot:actions>
                    @if ($changesAgents)
                        @include('register::partials.agent-dialog', [
                            'id' => "household-agent-{$household->id}",
                            'title' => $agentNow?->agency ? 'Change the managing agent' : 'Add a managing agent',
                            'trigger' => $agentNow?->agency ? 'Change' : 'Add a managing agent',
                            'action' => $ownerControls ? route('register.my-lots.households.managing-agent', ['lot' => $lot->id, 'household' => $household->id], false) : route('register.households.managing-agent', $household->id, false),
                            'current' => $agentNow?->agency,
                            'date' => $today,
                        ])
                    @endif
                    @if ($agentNow?->agency)
                        @include('register::lots._agency-edit', ['agency' => $agentNow->agency, 'id' => "agency-edit-household-{$household->id}"])
                    @endif
                </x-slot:actions>
            @endif
        </x-fact>
    @endif

    @can('edit-register')
        @php($packDialog = "info-pack-{$household->id}")
        <x-fact label="Info pack">
            @if ($infoPack)
                Given @date($infoPack->info_pack_given_on)
                @include('register::partials.withdraw', ['action' => route('register.info-packs.withdraw', $infoPack->id, false), 'what' => 'the info pack date'])
            @else
                <span class="text-bend-soft">Not recorded</span>
            @endif
            <x-slot:actions>
                <x-dialog :id="$packDialog" title="Info pack given" trigger="Record">
                    <form method="POST" action="{{ route('register.households.info-pack', $household->id, false) }}" class="flex flex-col gap-3">
                        @csrf
                        <input type="hidden" name="dialog" value="{{ $packDialog }}">
                        <x-field label="Info pack given on" type="date" name="info_pack_given_on" required :error="null" :old="false" />
                        <div class="flex gap-2">
                            <x-button size="sm">Record</x-button>
                            <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                        </div>
                    </form>
                </x-dialog>
            </x-slot:actions>
        </x-fact>
    @endcan
</dl>

<h3 class="mt-4 mb-2 text-sm font-semibold uppercase tracking-wide text-bend-soft">People</h3>
<div class="flex flex-col gap-2">
    @forelse ($occupancies as $occupancy)
        @include('register::lots._resident', ['occupancy' => $occupancy])
    @empty
        <p class="text-sm text-bend-soft">{{ $history ? 'Nobody has lived here yet.' : 'Nobody lives here now.' }}</p>
    @endforelse
</div>

@can('edit-register')
    <p class="mt-4 print:hidden">
        <a href="{{ route('register.households.move-in', $household->id, false) }}" class="inline-flex items-center rounded-lg border border-transparent bg-bend-orange px-3 py-1.5 text-sm font-semibold text-white hover:bg-bend-orange-dark no-underline">Someone is moving in</a>
    </p>
@endcan
