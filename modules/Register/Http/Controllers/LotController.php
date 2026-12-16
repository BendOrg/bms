<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Modules\Core\Models\Policy;
use Modules\Core\Models\PolicyVersion;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\PolicySignature;
use Modules\Register\Register\Agencies;
use Modules\Register\Register\OwnerTenancies;
use Modules\Register\Register\PolicySignatures;
use Modules\Register\Register\Withdrawals;

/**
 * One lot's page, for whoever may see that lot (see-lot): officers and auditors see its history too, a
 * resident or owner the current and upcoming records only. Adding and editing a lot need edit-register.
 */
class LotController extends Controller
{
    public function show(Request $request, int $lot): View
    {
        $lot = Lot::current()->findOrFail($lot);
        Gate::authorize('see-lot', $lot);

        $today = now()->timezone('Australia/Sydney')->toDateString();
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

        $owners = LotOwner::current()->where('lot_id', $lot->id)->with(['contact', 'agency'])
            ->when(! $history, fn ($q) => $q->where(fn ($q) => $q->whereNull('owned_to')->orWhere('owned_to', '>', $today)))
            ->orderByDesc('owned_from')->orderByDesc('id')->get();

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
            'households' => $households,
            // What each household owes and has signed, read once for all of them rather than in the view (#187).
            'owedByHousehold' => PolicySignatures::statusForMany($households, $today),
            'recordedByHousehold' => Gate::allows('record-signatures') ? PolicySignature::current()->whereIn('household_id', $households->pluck('id'))
                ->with(['contact', 'version.policy'])->orderByDesc('signed_on')->orderByDesc('id')->get()->groupBy('household_id') : collect(),
            'signable' => Gate::allows('record-signatures') ? PolicyVersion::query()->with('policy')->where('status', PolicyVersion::ACCEPTED)
                ->whereIn('policy_id', Policy::query()->where('signed_by', 'invoice_recipients')->select('id'))
                ->get()->sortBy(fn (PolicyVersion $v) => [(string) $v->policy->getAttribute('title'), -$v->number]) : collect(),
            // People looked after by a carer today, for the "looked after" badge.
            'lookedAfter' => CarerLink::query()->inForce()->pluck('contact_id')->all(),
            'today' => $today,
            'history' => $history,
        ]);
    }

    public function create(): View
    {
        return view('register::lots.create');
    }

    public function store(Request $request): RedirectResponse
    {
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

    public function edit(int $lot): View
    {
        $lot = Lot::current()->findOrFail($lot);

        return view('register::lots.edit', ['lot' => $lot, 'blockers' => app(Withdrawals::class)->lotBlockers($lot)]);
    }

    public function update(Request $request, int $lot): RedirectResponse
    {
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
