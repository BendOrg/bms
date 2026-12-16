<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\CurrencyChoice;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Register\Agencies;
use Modules\Register\Register\OwnerTenancies;
use Modules\Register\Register\RoleHelp;
use Modules\Register\Register\Withdrawals;
use Modules\WorkHours\Obligations\NoPeriodBefore;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Reports\HouseholdHours;

class LotController extends Controller
{
    public function show(Request $request, int $lot)
    {
        $lot = Lot::current()->findOrFail($lot);
        Gate::authorize('see-lot', $lot);

        $on = now()->timezone('Australia/Sydney');
        $workHoursOn = app(ModuleRegistry::class)->isOn('workhours');

        $today = $on->toDateString();
        // Who owned the lot and lived on it before is the officers' and auditors' to see; a resident, visitor
        // or owner sees the current and upcoming records only (#192).
        $history = Gate::allows('view-register');

        $households = Household::current()
            ->where('lot_id', $lot->id)
            ->with([
                'occupancies' => fn ($q) => $q->when(! $history, fn ($q) => $q->where(fn ($q) => $q->whereNull('moved_out')->orWhere('moved_out', '>', $today))),
                'occupancies.contact', 'electricityAgreements', 'agents.agency',
            ])
            ->get()
            ->sortBy('label', SORT_NATURAL)
            ->values();

        // The (i) help and the "no work hours" note follow the policy setting; without one, or with the
        // work hours module off, they are left out.
        $owing = null;
        $roleHelp = [];
        if ($workHoursOn) {
            try {
                $owing = RoleHelp::owing($on);
                $roleHelp = collect(array_keys(Occupancy::ROLES))->mapWithKeys(fn (string $role) => [$role => RoleHelp::for($role, $on)])->all();
            } catch (MissingPolicySetting) {
                $owing = null;
                $roleHelp = [];
            }
        }

        // This period's hours for each household the viewer may see, keyed by household id; the vacant share
        // (no household) is kept apart. A missing setting or no period yet leaves them out.
        $householdHours = [];
        $vacantShare = null;
        $hoursPeriod = null;
        if ($workHoursOn) {
            // A malformed setting (empty or not a number) is left out like a missing one.
            try {
                $period = app(PeriodCalendar::class)->containing(CarbonImmutable::parse($on->toDateString()));
                foreach (app(HouseholdHours::class)->for($period, $request->user(), $lot->id) as $figure) {
                    if ($figure->householdId === null) {
                        $vacantShare = $figure;
                    } else {
                        $householdHours[$figure->householdId] = $figure;
                    }
                }
                $hoursPeriod = $period;
            } catch (MissingPolicySetting|NoPeriodBefore|\UnexpectedValueException $e) {
                // Left out of the page, but a malformed setting still reaches the log.
                if ($e instanceof \UnexpectedValueException) {
                    report($e);
                }
                $householdHours = [];
                $vacantShare = null;
                $hoursPeriod = null;
            }
        }

        $owners = LotOwner::current()->where('lot_id', $lot->id)->with(['contact', 'agency'])
            ->when(! $history, fn ($q) => $q->where(fn ($q) => $q->whereNull('owned_to')->orWhere('owned_to', '>', $today)))
            ->orderByDesc('owned_from')->orderByDesc('id')->get();
        // Each owner's currency choices for the work-hour bill, newest first, and the alternative's name.
        $currencyChoices = collect();
        $altCurrencyName = null;
        if ($workHoursOn) {
            $currencyChoices = CurrencyChoice::current()->whereIn('lot_owner_id', $owners->pluck('id'))
                ->orderByDesc('effective_from')->orderByDesc('id')->get()->groupBy('lot_owner_id');
            try {
                $altCurrencyName = trim(setting('wh.alt_currency_name', $on)) ?: null;
            } catch (MissingPolicySetting) {
                $altCurrencyName = null;
            }
        }

        // An owner who may manage the lot's tenancies gets the owner controls; an officer keeps their own only.
        $mayManage = Gate::allows('manage-tenancies-on', $lot);
        $ownerControls = $mayManage && Gate::denies('edit-register');
        $ownerActsOn = [];
        $ownerWithdrawable = [];
        $ownerWithdrawableAgents = [];
        if ($ownerControls) {
            $tenancies = app(OwnerTenancies::class);
            $lotOwnerIds = $tenancies->ownerIdsOf($lot);
            $acts = $households->flatMap->occupancies
                ->filter(fn (Occupancy $o) => $tenancies->mayActOnAmong($request->user(), $o, $lotOwnerIds));
            $ownerActsOn = $acts->pluck('id')->all();
            $ownerships = $tenancies->ownershipsOn($request->user(), $lot);
            $withFinal = $tenancies->withFinalAccounts($acts->pluck('id')->all());
            $ownerWithdrawable = $acts->filter(fn (Occupancy $o) => $tenancies->mayWithdrawAmong($o, $ownerships, $withFinal))
                ->pluck('id')->all();
            // Household agent records an owner may withdraw: those that began during their ownership (#183).
            $ownerWithdrawableAgents = $households->flatMap->agents
                ->filter(fn ($record) => $tenancies->beganDuring($record->applies_from->toDateString(), $ownerships))
                ->pluck('id')->all();
        }

        // The agent pop-ups, for officers and the lot's owners: the agency list, and for an owner which of
        // the agencies shown today they may change (only one no other lot uses).
        $changesAgents = Gate::allows('edit-register') || $ownerControls;
        $agencies = $changesAgents ? app(Agencies::class)->list() : collect();
        $ownerMayEdit = [];
        if ($ownerControls) {
            $shown = $owners->filter(fn (LotOwner $o) => $o->owned_to === null || $o->owned_to->toDateString() > $today)->pluck('agency')
                ->merge($households->map(fn (Household $h) => $h->agentOn($today)?->agency))
                ->filter()->unique('id');
            foreach ($shown as $agency) {
                $ownerMayEdit[$agency->id] = app(Agencies::class)->ownerMayEdit($agency, $request->user());
            }
        }

        return view('register::lots.show', [
            'lot' => $lot,
            'changesAgents' => $changesAgents,
            'agencies' => $agencies,
            'ownerMayEdit' => $ownerMayEdit,
            'ownerControls' => $ownerControls,
            'ownerActsOn' => $ownerActsOn,
            'ownerWithdrawable' => $ownerWithdrawable,
            'ownerWithdrawableAgents' => $ownerWithdrawableAgents,
            'seesAgents' => $mayManage || Gate::allows('view-register'),
            'owners' => $owners,
            'currencyChoices' => $currencyChoices,
            'altCurrencyName' => $altCurrencyName,
            'households' => $households,
            // People looked after by a carer today, for the "looked after" badge.
            'lookedAfter' => CarerLink::query()->inForce()->pluck('contact_id')->all(),
            'today' => $today,
            'history' => $history,
            'owing' => $owing,
            'roleHelp' => $roleHelp,
            'householdHours' => $householdHours,
            'vacantShare' => $vacantShare,
            'hoursPeriod' => $hoursPeriod,
        ]);
    }

    public function create()
    {
        Gate::authorize('edit-register');

        return view('register::lots.create');
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('edit-register');
        $data = $this->validated($request, null);
        $label = $data['household_label'];
        unset($data['household_label']);

        // Every lot has at least one household; an empty lot is one whose household has nobody living in it.
        $lot = DB::transaction(function () use ($data, $label) {
            $lot = new Lot;
            $lot->fill($data);
            $lot->save();

            $household = new Household;
            $household->lot_id = $lot->id;
            $household->label = trim($label);
            $household->save();

            return $lot;
        });

        return redirect("/register/lots/{$lot->id}")->with('status', "Lot {$lot->lot_no} is added, with its household.");
    }

    public function edit(int $lot)
    {
        Gate::authorize('edit-register');

        $lot = Lot::current()->findOrFail($lot);

        return view('register::lots.edit', ['lot' => $lot, 'blockers' => app(Withdrawals::class)->lotBlockers($lot)]);
    }

    public function update(Request $request, int $lot): RedirectResponse
    {
        Gate::authorize('edit-register');
        $lot = Lot::current()->findOrFail($lot);

        // An instance save, so the audit entry keeps the before and after.
        $lot->fill($this->validated($request, $lot));
        $lot->save();

        return redirect("/register/lots/{$lot->id}")->with('status', "Lot {$lot->lot_no} is saved.");
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Lot $lot): array
    {
        $data = $request->validate([
            'lot_no' => ['required', 'string', 'max:20', Rule::unique('lots', 'lot_no')->whereNull('withdrawn_at')->ignore($lot?->id)],
            'unit_entitlement' => ['required', 'numeric', 'min:0', 'max:999999.99'],
            'households_count' => ['required', 'integer', 'min:1', 'max:20'],
            'notes' => ['nullable', 'string', 'max:2000'],
            // A new lot comes with its first household: every lot has at least one.
            ...($lot === null ? ['household_label' => ['required', 'string', 'max:60']] : []),
        ], [
            'lot_no.required' => 'Give the lot number.',
            'lot_no.unique' => 'Another lot already has that number.',
            'unit_entitlement.required' => 'Give the unit entitlement as a number.',
            'unit_entitlement.numeric' => 'Give the unit entitlement as a number.',
            'households_count.required' => 'Give how many households are registered.',
            'households_count.min' => 'A lot has at least one household. An empty lot is one whose household has nobody living in it.',
            'household_label.required' => 'Give the first household a label, such as the house number or 4a.',
        ]);

        $data['lot_no'] = trim($data['lot_no']);
        // Written as the database holds it, so an unchanged value is not seen as a change.
        $data['unit_entitlement'] = number_format((float) $data['unit_entitlement'], 2, '.', '');
        $data['households_count'] = (int) $data['households_count'];
        $notes = trim((string) ($data['notes'] ?? ''));
        $data['notes'] = $notes === '' ? null : $notes;

        return $data;
    }
}
