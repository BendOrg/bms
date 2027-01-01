<?php

namespace Modules\WorkHours\Obligations;

use Modules\Core\Pages\Format;

/**
 * The words for what the calculator works out, in one place (#205): its notes, who a lot's line is
 * billed to, the currency a bill is paid in, and the descriptions on the shortfall list. The
 * calculator returns enums and values; nothing branches on these words.
 */
final class ObligationWords
{
    public static function note(Note $note): string
    {
        return match ($note->kind) {
            NoteKind::NotOwingRole => 'staying temporarily (visitor or house-sitter) – no hours owed here',
            NoteKind::Exempt => "exempt ({$note->ref})",
            NoteKind::PartlyExempt => "partly exempt ({$note->ref})",
            NoteKind::PartOfPeriod => "part of the period ({$note->days} days)",
            NoteKind::OwedOnAnotherLot => 'also owed hours in another lot this period',
            NoteKind::LivesOnSeveralLots => 'lives on more than one lot at once, and owes hours on each',
            NoteKind::OwnerOfVacantLot => 'owner of a vacant lot',
            NoteKind::OwnerWhileWithoutResidents => "owner – lot without residents for {$note->days} days",
            NoteKind::OwnsLotWithNoResidents => "owner of lot {$note->ref}, which has no residents",
            NoteKind::OwnsLotWithoutResidents => "owner of lot {$note->ref}, without residents for {$note->days} days",
            NoteKind::OrganisationBilling => match ($note->arrangement) {
                OrgArrangement::Exempt => 'the organisation is exempt from paying for work hours',
                OrgArrangement::MissingHours => 'the organisation has no work hours deal, so it pays for hours not worked',
                default => match ($note->orgBilling) {
                    OrgBilling::AllHours => 'the organisation pays for all hours owed',
                    OrgBilling::Shortfall => 'the organisation pays for hours not worked',
                    OrgBilling::Residents => 'each resident is billed for their own shortfall',
                    OrgBilling::None, null => 'not billed',
                }.' (policy setting)',
            },
            NoteKind::OrganisationAllHours => $note->householdDays === []
                ? 'no household lived in during the period, so 0 h'
                : self::householdsLivedIn($note->householdDays, (int) $note->days).': '.Format::hours($note->hours).' h a household for the whole period, so '
                    .Format::hours($note->totalHours).' h at '.($note->inAlternative ? '*' : '$').Format::number($note->money),
            NoteKind::OrganisationPooled => "Pooled under the organisation's deal (from ".Format::dateLong($note->since).'): '
                .self::lots($note->lotNos).' owed '.Format::hours($note->owed).' h and did '.Format::hours($note->done).' h, '
                .Format::hours($note->totalHours).' h short in all; this lot carries '.Format::hours($note->hours).' h.',
            NoteKind::OrganisationSharedWork => "Hours shared under the organisation's deal (from ".Format::dateLong($note->since).'): '
                .Format::hours($note->hours)." h of the households' own count here, "
                .($note->totalHours?->isPositive() ? 'and '.Format::hours($note->totalHours).' h over from other households, ' : '')
                .'so '.Format::hours($note->done).' of '.Format::hours($note->owed).' h count as worked.',
            NoteKind::PassOn => 'pass on '.Format::money($note->money).' to '.$note->ref,
        };
    }

    /**
     * @param  list<Note>  $notes
     * @return list<string>
     */
    public static function notes(array $notes): array
    {
        return array_map(self::note(...), $notes);
    }

    /** The "bill to" words of a lot's line; $payer is the payer's name for BillMode::Payer. */
    public static function billTo(BillMode $mode, ?string $payer): string
    {
        return match ($mode) {
            BillMode::Payer => (string) $payer,
            BillMode::EachPerson => 'each person',
            BillMode::EachHousehold => 'each household',
            BillMode::NotBilled => 'not billed',
            BillMode::NoOwner => 'no owner recorded',
        };
    }

    /** The payer of a household's bill when no resident of it is recorded. */
    public static function noPayer(): string
    {
        return 'no one recorded';
    }

    /** The currency a bill is paid in: Dollars, the alternative currency's name, or 'not recorded'. */
    public static function currency(?PayCurrency $currency, ?string $alternativeName): string
    {
        return match ($currency) {
            null => 'not recorded',
            PayCurrency::Dollars => 'Dollars',
            PayCurrency::Alternative => (string) $alternativeName,
        };
    }

    /** Whether these words of currency(), kept on a bill too, name the alternative currency (#467). */
    public static function isAlternative(?string $currency): bool
    {
        return ! in_array((string) $currency, ['', self::currency(null, null), self::currency(PayCurrency::Dollars, null)], true);
    }

    /** The description of a shortfall line, as it goes on the invoice. */
    public static function shortfall(ShortfallReason $reason): string
    {
        if ($reason->kind === ShortfallKind::AllHoursOwed) {
            return 'all hours owed for '.self::householdsLivedIn($reason->householdDays, (int) $reason->periodDays).", {$reason->periodLabel}";
        }
        if ($reason->kind === ShortfallKind::PooledShort) {
            return "work hours short, {$reason->periodLabel}, pooled with ".self::lots($reason->lotNos)." under the organisation's deal";
        }
        $whose = array_map(fn (BilledPart $p): string => self::billedName($p).' '.Format::hours($p->hours).' h', $reason->parts);

        return "work hours short, {$reason->periodLabel}".($whose === [] ? '' : ': '.implode(', ', $whose));
    }

    /**
     * The households an organisation pays all hours for and the days each was lived in (#202):
     * "2 households, lived in for 184 and 92 days of 184".
     *
     * @param  list<int>  $days  one per household, most first
     */
    private static function householdsLivedIn(array $days, int $periodDays): string
    {
        $count = count($days);
        $households = $count.($count === 1 ? ' household' : ' households');
        if (array_filter($days, fn (int $d): bool => $d !== $periodDays) === []) {
            return "{$households}, lived in for all {$periodDays} days of the period";
        }
        $last = (string) array_pop($days);
        $list = $days === [] ? $last : implode(', ', $days).' and '.$last;

        return "{$households}, lived in for {$list} ".($count === 1 && $last === '1' ? 'day' : 'days')." of {$periodDays}";
    }

    /**
     * Lots named in a sentence: "lot 3", "lots 3 and 4", "lots 3, 4 and 6".
     *
     * @param  list<string>  $lotNos
     */
    private static function lots(array $lotNos): string
    {
        if (count($lotNos) < 2) {
            return 'lot '.implode('', $lotNos);
        }
        $last = array_pop($lotNos);

        return 'lots '.implode(', ', $lotNos).' and '.$last;
    }

    /** How a person appears on the invoice: their name, or "vacant lot", naming the owner when several owe it. */
    private static function billedName(BilledPart $part): string
    {
        if (! $part->vacantLot) {
            return $part->name;
        }

        return $part->named ? "vacant lot ({$part->name})" : 'vacant lot';
    }
}
