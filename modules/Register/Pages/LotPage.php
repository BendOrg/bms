<?php

namespace Modules\Register\Pages;

use Illuminate\Support\Facades\Gate;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Policy;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Support\BendDate;
use Modules\Register\Api\RegisterReader;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\PolicySignature;
use Modules\Register\Occupancy\Agencies;
use Modules\Register\Occupancy\OwnerTenancies;
use Modules\Register\Occupancy\StaysToSettle;
use Modules\Register\Signatures\PolicySignatures;

/**
 * Everything the lot page shows, read and worked out here rather than in its views (#220): the households
 * with a HouseholdCard each, the owners, and what the person looking may do on the page.
 */
class LotPage
{
    public function __construct(private readonly OwnerTenancies $tenancies, private readonly Agencies $agencies, private readonly StaysToSettle $stays) {}

    /** @return array<string, mixed> the view's variables */
    public function data(Lot $lot, Contact $user): array
    {
        $today = BendDate::todayString();
        // Who owned the lot and lived on it before is the officers' and auditors' to see; a resident, visitor
        // or owner sees the current and upcoming records only (#192).
        $history = Gate::forUser($user)->allows('view-register');
        $officer = Gate::forUser($user)->allows('edit-register');
        $recordsSignatures = Gate::forUser($user)->allows('record-signatures');

        $households = Household::current()
            ->where('lot_id', $lot->id)
            ->with([
                'occupancies' => fn ($q) => $q->when(! $history, fn ($q) => $q->notEndedBy($today)),
                'occupancies.contact', 'electricityAgreements', 'agents.agency',
            ])
            ->get()
            ->sortBy('label', SORT_NATURAL)
            ->values();

        $owners = LotOwner::current()->where('lot_id', $lot->id)->with(['contact', 'agency'])
            ->when(! $history, fn ($q) => $q->notEndedBy($today))
            ->orderByDesc('owned_from')->orderByDesc('id')->get();

        // An owner who may manage the lot's tenancies gets the owner controls; an officer keeps their own only.
        $mayManage = Gate::forUser($user)->allows('manage-tenancies-on', $lot);
        $ownerControls = $mayManage && ! $officer;
        $ownerActsOn = [];
        $ownerWithdrawable = [];
        $ownerWithdrawableAgents = [];
        if ($ownerControls) {
            $lotOwnerIds = $this->tenancies->ownerIdsOf($lot);
            $acts = $households->flatMap->occupancies
                ->filter(fn (Occupancy $o) => $this->tenancies->mayActOnAmong($user, $o, $lotOwnerIds));
            $ownerActsOn = $acts->pluck('id')->all();
            $ownerships = $this->tenancies->ownershipsOn($user, $lot);
            $withFinal = $this->tenancies->withFinalAccounts($acts->pluck('id')->all());
            $ownerWithdrawable = $acts->filter(fn (Occupancy $o) => $this->tenancies->mayWithdrawAmong($o, $ownerships, $withFinal))
                ->pluck('id')->all();
            // Household agent records an owner may withdraw: those that began during their ownership (#183).
            $ownerWithdrawableAgents = $households->flatMap->agents
                ->filter(fn ($record) => $this->tenancies->beganDuring($record->applies_from->toDateString(), $ownerships))
                ->pluck('id')->all();
        }

        // The agent pop-ups, for officers and the lot's owners: the agency list, and for an owner which of
        // the agencies shown today they may change (only one no other lot uses).
        $changesAgents = $officer || $ownerControls;
        $agencies = $changesAgents ? $this->agencies->list() : collect();
        $ownerMayEdit = [];
        if ($ownerControls) {
            $shown = $owners->filter(fn (LotOwner $o) => $o->hasNotEndedBy($today))->pluck('agency')
                ->merge($households->map(fn (Household $h) => $h->agentOn($today)?->agency))
                ->filter()->unique('id');
            foreach ($shown as $agency) {
                $ownerMayEdit[$agency->id] = $this->agencies->ownerMayEdit($agency, $user);
            }
        }

        // What each household owes and has signed, read once for all of them rather than in the view (#187).
        $owedByHousehold = PolicySignatures::statusForMany($households, $today);
        $recordedByHousehold = $recordsSignatures ? PolicySignature::current()->whereIn('household_id', $households->pluck('id'))
            ->with(['contact', 'version.policy'])->orderByDesc('signed_on')->orderByDesc('id')->get()->groupBy('household_id') : collect();
        $cards = [];
        foreach ($households as $household) {
            $cards[$household->id] = new HouseholdCard($lot, $household, $today, $owedByHousehold[$household->id] ?? [],
                $recordedByHousehold->get($household->id, collect()), $officer, $ownerWithdrawableAgents);
        }

        // An owner sets the agent on their own ownership only, not a co-owner's (#184).
        $agentChangeable = $owners->filter(fn (LotOwner $o) => $changesAgents && (! $ownerControls || (int) $o->contact_id === (int) $user->id))
            ->pluck('id')->all();

        return [
            'lot' => $lot,
            // What the page slots of other modules get: Register's records, not its models.
            'lotRecord' => RegisterReader::lotOf($lot),
            'ownerRecords' => $owners->mapWithKeys(fn (LotOwner $o) => [$o->id => RegisterReader::ownershipOf($o)])->all(),
            'stayRecords' => $households->flatMap->occupancies->mapWithKeys(fn (Occupancy $o) => [$o->id => RegisterReader::stayOf($o)])->all(),
            // One definition of owning on a day (#182): a buyer entered ahead is not an owner yet, the seller still is.
            'ownersNow' => $owners->filter(fn (LotOwner $o) => $o->isOwningOn($today))->count(),
            'agentChangeable' => $agentChangeable,
            'officer' => $officer,
            'changesAgents' => $changesAgents,
            'agencies' => $agencies,
            'ownerMayEdit' => $ownerMayEdit,
            'otherLotsNote' => Agencies::OTHER_LOTS,
            'ownerControls' => $ownerControls,
            // Any owner of the lot says who of them pays, as an officer does (#475).
            'choosesPayer' => $officer || $ownerControls,
            'ownerActsOn' => $ownerActsOn,
            'ownerWithdrawable' => $ownerWithdrawable,
            // Stays people recorded for themselves that this owner may confirm, an owner who is an officer too (#452).
            'ownerConfirms' => $mayManage ? $this->stays->toConfirmBy($user)->pluck('id')->all() : [],
            // An officer sees which stays wait for an answer, and settles one on the page with the owners' changes (#484).
            'officerConfirms' => $officer ? $this->stays->toConfirm()->whereIn('household_id', $households->modelKeys())->pluck('id')->all() : [],
            'seesAgents' => $mayManage || $history,
            'owners' => $owners,
            'households' => $households,
            'cards' => $cards,
            'signable' => $recordsSignatures ? PolicyVersion::query()->with('policy')->where('status', PolicyVersion::ACCEPTED)
                ->whereIn('policy_id', Policy::query()->where('signed_by', 'invoice_recipients')->select('id'))
                ->get()->sortBy(fn (PolicyVersion $v) => [(string) $v->policy->getAttribute('title'), -$v->number]) : collect(),
            // People looked after by a carer today, for the "looked after" badge.
            'lookedAfter' => CarerLink::query()->inForce()->pluck('contact_id')->all(),
            'today' => $today,
            'history' => $history,
        ];
    }
}
