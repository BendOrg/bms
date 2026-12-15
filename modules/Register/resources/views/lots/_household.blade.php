{{-- What sits inside a household's fold on the lot page: a fact sheet, then the people as folded cards, then the
     one main action. Needs $household and the lot page's variables. --}}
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
    $agentNow = $household->agentOn($today);
    $agentFuture = $household->agents->filter(fn ($a) => $a->applies_from->toDateString() > $today)->sortBy('applies_from');
    $withdrawAgent = fn ($record) => Gate::allows('edit-register') ? "/register/household-agents/{$record->id}/withdraw" : "/my-lots/{$lot->id}/household-agents/{$record->id}/withdraw";
@endphp

<dl class="divide-y divide-bend-line">
    <x-fact label="Household">
        @php
            $traits = array_filter([
                $household->pays_electricity ? 'Pays electricity' : 'Pays no electricity',
                app(\Modules\Core\Modules\ModuleRegistry::class)->isOn('workhours') ? ($household->does_work_hours ? 'does work hours' : 'does no work hours') : null,
            ]);
        @endphp
        {{ implode(', ', $traits) }}
        @can('edit-register')
            <x-slot:actions>
                <a href="/register/households/{{ $household->id }}/edit" class="text-sm text-bend-teal underline hover:text-bend-teal-dark">Edit the household</a>
            </x-slot:actions>
        @endcan
    </x-fact>

    @php
        $hours = $householdHours[$household->id] ?? null;
    @endphp
    @if ($hours)
        @php
            $h = fn (float $v) => rtrim(rtrim(number_format($v, 2), '0'), '.');
        @endphp
        <x-fact label="Work hours">
            {{ $hoursPeriod->label() }}, so far: {{ $h($hours->owed) }} h owed, {{ $h($hours->done) }} h done, {{ $h($hours->left) }} h left
            @if ($hours->people !== null)
                @foreach ($hours->people as $person)
                    <span class="block text-sm">{{ $person->name }}: {{ $h($person->owed) }} h owed, {{ $h($person->done) }} h done, {{ $h($person->left) }} h left</span>
                @endforeach
            @endif
            <x-slot:actions>
                <a href="/work-hours" class="text-sm text-bend-teal underline hover:text-bend-teal-dark">Earlier periods on My hours</a>
            </x-slot:actions>
        </x-fact>
    @endif

    @foreach ($owed as $entry)
        <x-fact :label="$entry['policy']->title">
            @if ($entry['signature'])
                <x-badge kind="signed">v{{ $entry['version']->number }} signed</x-badge>
                <span class="text-sm">by {{ $entry['payer']->contact->name }}, {{ $entry['signature']->signed_on->format('j M Y') }}</span>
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
        @php
            $signable = \Modules\Core\Models\PolicyVersion::query()->with('policy')->where('status', 'accepted')
                ->whereIn('policy_id', \Modules\Core\Models\Policy::query()->where('signed_by', 'invoice_recipients')->select('id'))
                ->get()->sortBy(fn ($v) => [$v->policy->title, -$v->number]);
            $signDialog = "signature-{$household->id}";
        @endphp
        <x-fact label="Signatures recorded">
            @forelse ($recorded as $signature)
                <span class="flex flex-wrap items-center gap-2 text-sm">
                    {{ $signature->version->policy->title }} v{{ $signature->version->number }}, signed by {{ $signature->contact->name }} {{ $signature->signed_on->format('j M Y') }}
                    @include('register::partials.withdraw', ['action' => "/register/signatures/{$signature->id}/withdraw", 'what' => $signature->version->policy->title.' v'.$signature->version->number])
                </span>
            @empty
                <span class="text-bend-soft">None</span>
            @endforelse
            <x-slot:actions>
                <x-dialog :id="$signDialog" title="Record a signature">
                    @if ($signable->isEmpty())
                        <p class="text-sm text-bend-soft">There is no accepted version of the Electricity Agreement to sign yet.
                            An officer enters it under @can('see-policies')<a href="/policies" class="text-bend-teal underline">Policies</a>@else Policies @endcan.</p>
                        <x-button type="button" variant="secondary" size="sm" data-dialog-close class="mt-3">Close</x-button>
                    @else
                        <form method="POST" action="/register/households/{{ $household->id }}/signatures" class="flex flex-col gap-3">
                            @csrf
                            <input type="hidden" name="dialog" value="{{ $signDialog }}">
                            <p class="text-sm text-bend-soft">{{ $payer ? 'Signed by '.$payer->contact->name.', who receives the household bills.' : 'Nobody here receives the household bills yet, so nobody can sign.' }}</p>
                            <x-input label="Version signed" type="select" name="policy_version_id" required full>
                                @foreach ($signable as $version)
                                    <option value="{{ $version->id }}">{{ $version->policy->title }} v{{ $version->number }}, in effect from {{ $version->in_effect_from->format('j M Y') }}</option>
                                @endforeach
                            </x-input>
                            <x-input label="Signed on" type="date" name="signed_on" required />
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
                <span class="text-sm text-bend-soft">since {{ $agentNow->applies_from->format('j M Y') }}</span>
            @else
                <span class="text-bend-soft">No managing agent</span>
            @endif
            @if ($changesAgents && $agentNow !== null)
                <span class="block">@include('register::partials.withdraw', ['action' => $withdrawAgent($agentNow), 'what' => 'the managing agent record from '.$agentNow->applies_from->format('j M Y')])</span>
            @endif
            @foreach ($agentFuture as $future)
                <span class="mt-1 block text-sm text-bend-soft">From {{ $future->applies_from->format('j M Y') }}: @if ($future->agency)@include('register::partials.agency-link', ['agency' => $future->agency])@else no managing agent @endif</span>
                @if ($changesAgents)
                    @include('register::partials.withdraw', ['action' => $withdrawAgent($future), 'what' => 'the managing agent record from '.$future->applies_from->format('j M Y')])
                @endif
            @endforeach
            @if ($changesAgents || $agentNow?->agency)
                <x-slot:actions>
                    @if ($changesAgents)
                        @include('register::partials.agent-dialog', [
                            'id' => "household-agent-{$household->id}",
                            'title' => $agentNow?->agency ? 'Change the managing agent' : 'Add a managing agent',
                            'trigger' => $agentNow?->agency ? 'Change' : 'Add a managing agent',
                            'action' => $ownerControls ? "/my-lots/{$lot->id}/households/{$household->id}/managing-agent" : "/register/households/{$household->id}/managing-agent",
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
                Given {{ $infoPack->info_pack_given_on->format('j M Y') }}
                @include('register::partials.withdraw', ['action' => "/register/info-packs/{$infoPack->id}/withdraw", 'what' => 'the info pack date'])
            @else
                <span class="text-bend-soft">Not recorded</span>
            @endif
            <x-slot:actions>
                <x-dialog :id="$packDialog" title="Info pack given" trigger="Record">
                    <form method="POST" action="/register/households/{{ $household->id }}/info-pack" class="flex flex-col gap-3">
                        @csrf
                        <input type="hidden" name="dialog" value="{{ $packDialog }}">
                        <x-input label="Info pack given on" type="date" name="info_pack_given_on" required />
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
        <p class="text-sm text-bend-soft">Nobody has lived here yet.</p>
    @endforelse
</div>

@can('edit-register')
    <p class="mt-4 print:hidden">
        <a href="/register/households/{{ $household->id }}/move-in" class="inline-flex items-center rounded-lg border border-transparent bg-bend-orange px-3 py-1.5 text-sm font-semibold text-white hover:bg-bend-orange-bright">Someone is moving in</a>
    </p>
@endcan
