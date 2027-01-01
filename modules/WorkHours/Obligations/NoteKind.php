<?php

namespace Modules\WorkHours\Obligations;

/**
 * Why a figure of the overview or of My hours is what it is. The calculator records one of these
 * for each reason; ObligationWords turns them into the words people read (#205).
 */
enum NoteKind: string
{
    /** Stays only in a role that owes no hours (visitor, house-sitter). */
    case NotOwingRole = 'not_owing_role';
    /** Exempt for every owing day; $ref is the decision. */
    case Exempt = 'exempt';
    /** Exempt for some days or at a share; $ref is the decision. */
    case PartlyExempt = 'partly_exempt';
    /** Owes for $days days, not the whole period. */
    case PartOfPeriod = 'part_of_period';
    /** Owes hours on another lot too, so the done hours are shared between them. */
    case OwedOnAnotherLot = 'owed_on_another_lot';
    /** My hours: lives on two lots or more at the same time, and owes on each. */
    case LivesOnSeveralLots = 'lives_on_several_lots';
    /** The vacant-lot owner's line, the lot without residents all period. */
    case OwnerOfVacantLot = 'owner_of_vacant_lot';
    /** The vacant-lot owner's line, the lot without residents for $days days. */
    case OwnerWhileWithoutResidents = 'owner_while_without_residents';
    /** My hours: owns lot $ref, which has no residents all period. */
    case OwnsLotWithNoResidents = 'owns_lot_with_no_residents';
    /** My hours: owns lot $ref, without residents for $days days. */
    case OwnsLotWithoutResidents = 'owns_lot_without_residents';
    /** An organisation's lot, billed as $orgBilling says. */
    case OrganisationBilling = 'organisation_billing';
    /** An organisation paying all hours: $hours a household for the share of $days each was lived in ($householdDays), $totalHours at $money an hour (#202). */
    case OrganisationAllHours = 'organisation_all_hours';
    /**
     * An organisation's lot pooled under its deal from $since (#411): the lots $lotNos owed $owed and did $done,
     * $totalHours short in all, of which this lot carries $hours.
     */
    case OrganisationPooled = 'organisation_pooled';
    /** An organisation that pays for all hours: the worked hours its households share under its deal (#448). */
    case OrganisationSharedWork = 'organisation_shared_work';
    /** $money passed on to $ref for the work done. */
    case PassOn = 'pass_on';
}
