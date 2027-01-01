<?php

use Modules\Core\Values\Hours;
use Modules\Core\Values\Money;
use Modules\WorkHours\Obligations\BilledPart;
use Modules\WorkHours\Obligations\BillMode;
use Modules\WorkHours\Obligations\Note;
use Modules\WorkHours\Obligations\NoteKind;
use Modules\WorkHours\Obligations\ObligationCalculator;
use Modules\WorkHours\Obligations\ObligationWords;
use Modules\WorkHours\Obligations\OrgBilling;
use Modules\WorkHours\Obligations\PayCurrency;
use Modules\WorkHours\Obligations\ShortfallKind;
use Modules\WorkHours\Obligations\ShortfallReason;
use Modules\WorkHours\tests\Unit\FactsBuilder;

/*
 * The calculator says why with values, not words (#205): code branches on a note's kind or a
 * shortfall line's reason, and ObligationWords writes what people read.
 */

/** @param  array<string, mixed>  $overrides */
function rsCalculator(array $overrides = []): ObligationCalculator
{
    return new ObligationCalculator(FactsBuilder::rules(array_merge([
        'hoursPerVacantLotPeriod' => 24.0,
        'ratePerHour' => 25.0,
        'billTo' => 'lot_owner',
        'orgBilling' => 'all_hours',
        'orgPassOn' => 'worked',
        'orgPassOnTo' => 'BENCH',
    ], $overrides)));
}

/**
 * @param  list<Note>  $notes
 * @return list<NoteKind>
 */
function rsKinds(array $notes): array
{
    return array_map(fn (Note $n): NoteKind => $n->kind, $notes);
}

it('gives a person\'s reasons as kinds with their values', function () {
    $f = FactsBuilder::halfYear()->person(1)
        ->stay(1, 10, 'tenant', '2026-10-01')
        ->exemption(1, '2026-10-01', '2026-10-31', 0.5, 'CC 3 Mar 2026')->build();

    $notes = rsCalculator()->owed($f, 1)->notes;

    expect(rsKinds($notes))->toBe([NoteKind::PartlyExempt, NoteKind::PartOfPeriod])
        ->and($notes[0]->ref)->toBe('CC 3 Mar 2026')
        ->and($notes[1]->days)->toBe(92);
});

it('says a visitor owes nothing with a kind', function () {
    $f = FactsBuilder::halfYear()->person(1)->stay(1, 10, 'visitor', '2026-01-01')->build();

    expect(rsKinds(rsCalculator()->owed($f, 1)->notes))->toBe([NoteKind::NotOwingRole]);
});

it('gives the vacant-lot owner\'s reasons as kinds', function () {
    $f = FactsBuilder::halfYear()->person(1)->person(5)
        ->stay(1, 10, 'tenant', '2020-01-01', '2026-09-30')
        ->owner(10, 5, '2015-01-01')
        ->lot(11)->owner(11, 5, '2015-01-01')->build();
    $calc = rsCalculator();
    $o = $calc->overview($f);

    $partly = array_values(array_filter($o->lots[0]->people, fn ($p) => $p->vacantOwner))[0]->notes;
    $whole = $o->lots[1]->people[0]->notes;
    $mine = $calc->myHours($f, 5)->notes;

    expect(rsKinds($partly))->toBe([NoteKind::OwnerWhileWithoutResidents])
        ->and($partly[0]->days)->toBe(92)
        ->and(rsKinds($whole))->toBe([NoteKind::OwnerOfVacantLot])
        ->and(rsKinds($mine))->toBe([NoteKind::OwnsLotWithoutResidents, NoteKind::OwnsLotWithNoResidents])
        ->and([$mine[0]->ref, $mine[0]->days, $mine[1]->ref])->toBe(['10', 92, '11']);
});

it('gives an organisation lot\'s reasons as kinds, with the sum and the pass-on as values', function () {
    $f = FactsBuilder::halfYear()->lot(10)
        ->person(1)->person(2)
        ->stay(1, 10, 'tenant', '2020-01-01', null, 1)
        ->stay(2, 10, 'tenant', '2020-01-01', null, 2)
        ->owner(10, 7, '2010-01-01', null, true)->pools(7, '2010-01-01')
        ->done(1, 6)->done(2, 4)->build();

    $notes = rsCalculator()->overview($f)->lots[0]->notes;

    expect(rsKinds($notes))->toBe([NoteKind::OrganisationBilling, NoteKind::OrganisationAllHours, NoteKind::OrganisationSharedWork, NoteKind::PassOn])
        ->and($notes[0]->orgBilling)->toBe(OrgBilling::AllHours)
        ->and([$notes[1]->householdDays, $notes[1]->days, $notes[1]->hours?->toFloat(), $notes[1]->totalHours?->toFloat(), $notes[1]->money?->toFloat()])->toBe([[184, 184], 184, 24.0, 48.0, 25.0])
        ->and([$notes[3]->money?->toFloat(), $notes[3]->ref])->toBe([250.0, 'BENCH'])
        ->and(ObligationWords::notes($notes))->toBe([
            'the organisation pays for all hours owed (policy setting)',
            '2 households, lived in for all 184 days of the period: 24 h a household for the whole period, so 48 h at $25',
            ObligationWords::note($notes[2]),
            'pass on $250.00 to BENCH',
        ]);
});

it('gives each shortfall line a structured reason', function () {
    $f = FactsBuilder::halfYear()->person(1, 'Alex Smith')->person(5, 'Eve Hart')->person(6, 'Finn Hart')
        ->stay(1, 10, 'tenant', '2020-01-01')->owner(10, 5, '2015-01-01')
        ->lot(11)->owner(11, 5, '2015-01-01', receivesInvoice: false)->owner(11, 6, '2016-01-01', receivesInvoice: true)
        ->done(1, 20)->build();
    $calc = rsCalculator(['vacantLotOwnersOwing' => 'each']);

    [$resident, $vacant] = $calc->shortfall($calc->overview($f));

    expect($resident->reason->kind)->toBe(ShortfallKind::HoursShort)
        ->and($resident->reason->periodLabel)->toBe($f->period->label())
        ->and($resident->reason->parts)->toEqual([new BilledPart('Alex Smith', 4.0)])
        ->and($vacant->reason->parts)->toEqual([
            new BilledPart('Eve Hart', 24.0, vacantLot: true, named: true),
            new BilledPart('Finn Hart', 24.0, vacantLot: true, named: true),
        ]);
});

it('gives an organisation billed for all hours a reason naming its households and the days lived in', function () {
    // Three households lived in all period; a fourth, nobody lived in, is not counted (#202).
    $f = FactsBuilder::halfYear()->lot(10)->owner(10, 7, '2010-01-01', null, true)->pools(7, '2010-01-01')
        ->person(1)->person(2)->person(3)
        ->stay(1, 10, 'tenant', '2020-01-01', null, 1)
        ->stay(2, 10, 'tenant', '2020-01-01', null, 2)
        ->stay(3, 10, 'tenant', '2020-01-01', null, 3)->build();
    $calc = rsCalculator();

    $line = $calc->shortfall($calc->overview($f))[0];

    expect([$line->reason->kind, $line->reason->householdDays, $line->reason->periodDays, $line->reason->parts])->toBe([ShortfallKind::AllHoursOwed, [184, 184, 184], 184, []])
        ->and($line->hours)->toBe(72.0)
        ->and($line->description)->toBe('all hours owed for 3 households, lived in for all 184 days of the period, '.$f->period->label());
});

it('writes every note, bill-to mode and currency in one place', function () {
    expect(ObligationWords::note(Note::exempt('Child', true)))->toBe('exempt (Child)')
        ->and(ObligationWords::note(Note::exempt('Child', false)))->toBe('partly exempt (Child)')
        ->and(ObligationWords::note(Note::owedOnAnotherLot()))->toBe('also owed hours in another lot this period')
        ->and(ObligationWords::note(Note::organisationBilling(OrgBilling::None)))->toBe('not billed (policy setting)')
        ->and(ObligationWords::note(Note::organisationAllHours([184, 92], 184, Hours::fromFloat(24.5), Hours::fromFloat(36.75), Money::fromFloat(30.5))))
        ->toBe('2 households, lived in for 184 and 92 days of 184: 24.5 h a household for the whole period, so 36.75 h at $30.5')
        ->and(ObligationWords::note(Note::organisationAllHours([], 184, Hours::fromFloat(24.5), Hours::zero(), Money::fromFloat(30.5))))
        ->toBe('no household lived in during the period, so 0 h')
        ->and(array_map(fn (BillMode $m) => ObligationWords::billTo($m, 'Ada Lane'), BillMode::cases()))
        ->toBe(['Ada Lane', 'each person', 'each household', 'not billed', 'no owner recorded'])
        ->and([ObligationWords::currency(null, 'Sapphs'), ObligationWords::currency(PayCurrency::Dollars, 'Sapphs'), ObligationWords::currency(PayCurrency::Alternative, 'Sapphs')])
        ->toBe(['not recorded', 'Dollars', 'Sapphs'])
        ->and(ObligationWords::shortfall(new ShortfallReason(ShortfallKind::HoursShort, 'Jul 2026 – Dec 2026', [new BilledPart('Eve Hart', 12.0, vacantLot: true, named: false)])))
        ->toBe('work hours short, Jul 2026 – Dec 2026: vacant lot 12 h')
        ->and(ObligationWords::shortfall(new ShortfallReason(ShortfallKind::HoursShort, 'Jul 2026 – Dec 2026')))
        ->toBe('work hours short, Jul 2026 – Dec 2026');
});
