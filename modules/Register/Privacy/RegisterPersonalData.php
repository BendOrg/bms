<?php

namespace Modules\Register\Privacy;

use Carbon\CarbonImmutable;
use Modules\Core\Models\Contact;
use Modules\Core\Privacy\BasePersonalData;
use Modules\Core\Privacy\Blocker;
use Modules\Core\Privacy\ContactReference;
use Modules\Core\Support\BendDate;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\FinalAccount;
use Modules\Register\Models\GroupMembership;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Occupancy\Agencies;

/** What the register holds about a person: where they live, what they own, whom they care for, which groups they convene. */
class RegisterPersonalData extends BasePersonalData
{
    /** Tables that record who withdrew a row. */
    private const WITHDRAWABLE = [
        'groups', 'group_memberships', 'lots', 'lot_owners', 'households', 'occupancies',
        'electricity_agreements', 'final_accounts', 'carer_links', 'household_agents', 'currency_choices', 'policy_signatures',
    ];

    public function module(): string
    {
        return 'register';
    }

    public function references(): array
    {
        $references = [
            new ContactReference('group_memberships', 'contact_id', ContactReference::KEPT),
            new ContactReference('lot_owners', 'contact_id', ContactReference::KEPT),
            new ContactReference('lot_owners', 'agent_contact_id', ContactReference::KEPT),
            new ContactReference('household_agents', 'agent_contact_id', ContactReference::KEPT),
            new ContactReference('occupancies', 'contact_id', ContactReference::KEPT),
            new ContactReference('electricity_agreements', 'contact_id', ContactReference::KEPT),
            new ContactReference('policy_signatures', 'contact_id', ContactReference::KEPT),
            new ContactReference('carer_links', 'contact_id', ContactReference::KEPT),
            new ContactReference('carer_links', 'carer_contact_id', ContactReference::KEPT),
            new ContactReference('owner_changes', 'owner_contact_id', ContactReference::KEPT),
            new ContactReference('owner_changes', 'contact_id', ContactReference::KEPT),
            new ContactReference('owner_changes', 'checked_by', ContactReference::ACTOR),
            // Who received the household's bills when the final account was raised (#191).
            new ContactReference('final_accounts', 'recipient_contact_id', ContactReference::KEPT),
            new ContactReference('final_accounts', 'done_by', ContactReference::ACTOR),
            new ContactReference('policy_signatures', 'recorded_by', ContactReference::ACTOR),
        ];
        foreach (self::WITHDRAWABLE as $table) {
            $references[] = new ContactReference($table, 'withdrawn_by', ContactReference::ACTOR);
        }

        return $references;
    }

    public function blockers(Contact $c): array
    {
        $blockers = [];
        $today = BendDate::todayString();

        $living = Occupancy::current()->where('contact_id', $c->id)->with('household')
            ->where(fn ($q) => $q->whereNull('moved_out')->orWhere('moved_out', '>', $today))->get();
        foreach ($living as $stay) {
            $blockers[] = new Blocker('lives-here', 'Lives in '.$stay->household->label.' now', 'Move them out first');
        }

        foreach ($living->where('receives_bills', true) as $stay) {
            $blockers[] = new Blocker('bill-recipient', 'Receives the bills for '.$stay->household->label, 'Choose another bill recipient');
        }

        $invoiced = LotOwner::current()->where('contact_id', $c->id)->where('receives_invoice', true)
            ->where(fn ($q) => $q->whereNull('owned_to')->orWhere('owned_to', '>', $today))->with('lot')->get();
        foreach ($invoiced as $ownership) {
            $blockers[] = new Blocker('invoice-recipient', 'Receives the invoice for Lot '.$ownership->lot->lot_no, 'Choose another owner of that lot to receive it');
        }

        $cared = CarerLink::current()->where('carer_contact_id', $c->id)->with('contact')->get();
        foreach ($cared as $link) {
            $blockers[] = new Blocker('carer', 'Carer for '.$link->contact->name, 'Hand the care on, or end the link');
        }

        $convened = GroupMembership::current()->where('contact_id', $c->id)->where('group_role', 'convenor')->with('group')->get();
        foreach ($convened as $membership) {
            $blockers[] = new Blocker('convenor', 'Convenor of '.$membership->group->label(), 'Choose another convenor, or stand them down', route('register.groups.show', $membership->group_id, false));
        }

        // An agency acting for an owner or a household today, or from a later date, is replaced there first.
        if ($c->isOrganisation()) {
            $links = app(Agencies::class)->currentLinks($c);
            foreach ($links['owners'] as $ownership) {
                $blockers[] = new Blocker('current-agent', 'Agent for Lot '.$ownership->lot->lot_no, 'Choose another agency there first');
            }
            foreach ($links['households'] as $record) {
                $blockers[] = new Blocker('current-agent', 'Agent for '.$record->household->label, 'Choose another agency there first');
            }
        }

        return $blockers;
    }

    /** Care of the person that has not ended is withdrawn, so no carer acts for a removed person. */
    public function endOnRemoval(Contact $c, string $reason): void
    {
        $today = BendDate::todayString();
        $links = CarerLink::query()->whereNull('withdrawn_at')->where('contact_id', $c->id)
            ->where(fn ($q) => $q->whereNull('to')->orWhere('to', '>', $today))->orderBy('id')->get();
        foreach ($links as $link) {
            $link->withdraw($reason);
        }
    }

    public function wipeFiles(Contact $c): int
    {
        return 0;
    }

    /** A current ownership, or a current home as a tenant. */
    public function isOnRoll(Contact $c): bool
    {
        $today = BendDate::todayString();

        return LotOwner::current()->where('contact_id', $c->id)
            ->where('owned_from', '<=', $today)->where(fn ($q) => $q->whereNull('owned_to')->orWhere('owned_to', '>', $today))->exists()
            || Occupancy::current()->where('contact_id', $c->id)->where('role', 'tenant')
                ->where('moved_in', '<=', $today)->where(fn ($q) => $q->whereNull('moved_out')->orWhere('moved_out', '>', $today))->exists();
    }

    /** The latest day an ownership or a tenancy of theirs ended. */
    public function leftRollOn(Contact $c): ?CarbonImmutable
    {
        $owned = LotOwner::current()->where('contact_id', $c->id)->whereNotNull('owned_to')->max('owned_to');
        $rented = Occupancy::current()->where('contact_id', $c->id)->where('role', 'tenant')->whereNotNull('moved_out')->max('moved_out');
        $days = array_filter([$owned, $rented]);

        return $days === [] ? null : CarbonImmutable::parse(max($days));
    }

    /** Ticked for a household's bills or a lot's invoices, or named on a final account as its recipient (#191). */
    public function hadBills(Contact $c): bool
    {
        return Occupancy::current()->where('contact_id', $c->id)->where('receives_bills', true)->exists()
            || LotOwner::current()->where('contact_id', $c->id)->where('receives_invoice', true)->exists()
            || FinalAccount::query()->where('recipient_contact_id', $c->id)->exists();
    }

    /** A final account for one of their stays that is not done. */
    public function billsStillOpen(Contact $c): bool
    {
        return FinalAccount::query()->whereNull('withdrawn_at')->whereNull('done_on')
            ->whereIn('occupancy_id', Occupancy::query()->where('contact_id', $c->id)->select('id'))->exists();
    }

    /** When the person's last final account was marked done (the record changes then, and only then). */
    public function billsClosedAt(Contact $c): ?CarbonImmutable
    {
        $at = FinalAccount::query()->whereNull('withdrawn_at')->whereNotNull('done_on')
            ->whereIn('occupancy_id', Occupancy::query()->where('contact_id', $c->id)->select('id'))->max('updated_at');

        return $at === null ? null : CarbonImmutable::parse($at);
    }
}
