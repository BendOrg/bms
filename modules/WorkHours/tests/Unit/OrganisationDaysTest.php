<?php

use Modules\WorkHours\Obligations\LotLine;
use Modules\WorkHours\Obligations\NoteKind;
use Modules\WorkHours\Obligations\ObligationCalculator;
use Modules\WorkHours\Obligations\ObligationWords;
use Modules\WorkHours\Obligations\ShortfallKind;
use Modules\WorkHours\tests\Unit\FactsBuilder;

/*
 * An organisation billed all hours pays for a household only for the days someone lived in it during
 * the period, split by days as a vacant lot's hours are (#209); a household nobody lived in costs
 * nothing (ruling of 17 Dec 2026, #202). The half-year Jul–Dec 2026 has 184 days; 24 h a period at $25.
 */

function odCalculator(): ObligationCalculator
{
    return new ObligationCalculator(FactsBuilder::rules([
        'hoursPerPeriod' => 24.0,
        'ratePerHour' => 25.0,
        'orgBilling' => 'all_hours',
        'orgPassOn' => 'none',
    ]));
}

/** The organisation's lot 10, owned all along by organisation 7. */
function odLot(): FactsBuilder
{
    return FactsBuilder::halfYear()->lot(10)->owner(10, 7, '2010-01-01', null, true)->pools(7, '2010-01-01');
}

function odLine(FactsBuilder $b): LotLine
{
    return odCalculator()->overview($b->build())->lots[0];
}

/** The lot's "all hours" note in words. */
function odWords(LotLine $line): string
{
    foreach ($line->notes as $note) {
        if ($note->kind === NoteKind::OrganisationAllHours) {
            return $note->words();
        }
    }
    throw new RuntimeException('No all-hours note');
}

it('bills a household lived in for the whole period in full', function () {
    $line = odLine(odLot()->person(1)->stay(1, 10, 'tenant', '2020-01-01', null, 1));

    expect($line->amount)->toBe(600.0)
        ->and(odWords($line))->toBe('1 household, lived in for all 184 days of the period: 24 h a household for the whole period, so 24 h at $25');
});

it('bills a household lived in for half the period for half the hours', function () {
    // 1 July to 30 September: 92 days.
    $line = odLine(odLot()->person(1)->stay(1, 10, 'tenant', '2020-01-01', '2026-09-30', 1));

    expect($line->amount)->toBe(300.0)
        ->and(odWords($line))->toBe('1 household, lived in for 92 days of 184: 24 h a household for the whole period, so 12 h at $25');
});

it('bills nothing for a household nobody lived in', function () {
    // Household 2 has nobody; household 3 only a visitor, who does not owe hours.
    $f = odLot()->person(1)->person(2)
        ->stay(1, 10, 'tenant', '2020-01-01', null, 1)
        ->stay(2, 10, 'visitor', '2026-08-01', '2026-08-20', 3);
    $line = odLine($f);

    expect($line->amount)->toBe(600.0)
        ->and(odWords($line))->toBe('1 household, lived in for all 184 days of the period: 24 h a household for the whole period, so 24 h at $25');

    $empty = odLine(odLot());
    $calc = odCalculator();
    expect($empty->amount)->toBe(0.0)
        ->and(odWords($empty))->toBe('no household lived in during the period, so 0 h')
        ->and($calc->shortfall($calc->overview(odLot()->build())))->toBe([]);
});

it('counts a day once when two people in one household overlap', function () {
    // 1 July – 31 October and 1 September – 31 December: every day of the period, once.
    $f = odLot()->person(1)->person(2)
        ->stay(1, 10, 'tenant', '2026-07-01', '2026-10-31', 1)
        ->stay(2, 10, 'family', '2026-09-01', '2026-12-31', 1);
    $line = odLine($f);

    expect($line->amount)->toBe(600.0)
        ->and(odWords($line))->toBe('1 household, lived in for all 184 days of the period: 24 h a household for the whole period, so 24 h at $25');
});

it('bills one day for a tenant moving in on the period\'s last day', function () {
    $line = odLine(odLot()->person(1)->stay(1, 10, 'tenant', '2026-12-31', null, 1));

    // 24 × 1 ÷ 184 = 0.1304… h, rounded to 0.13 h; at $25, $3.25.
    expect($line->amount)->toBe(3.25)
        ->and(odWords($line))->toBe('1 household, lived in for 1 day of 184: 24 h a household for the whole period, so 0.13 h at $25');
});

it('rounds the lot\'s hours once, to the hundredth', function () {
    // Two households of 11 days each: 24 × 22 ÷ 184 = 2.8696 h, so 2.87 h; each rounded apart would give 2.86.
    $f = odLot()->person(1)->person(2)->person(3)
        ->stay(1, 10, 'tenant', '2026-07-01', '2026-07-11', 1)
        ->stay(2, 10, 'tenant', '2026-07-01', '2026-07-11', 2)
        ->stay(3, 10, 'tenant', '2026-12-01', '2026-12-31', 3);
    $calc = odCalculator();
    $o = $calc->overview($f->build());
    [$line] = $calc->shortfall($o);

    // 24 × (11 + 11 + 31) ÷ 184 = 6.913 h, so 6.91 h at $25: $172.75.
    expect($o->lots[0]->amount)->toBe(172.75)
        ->and(odWords($o->lots[0]))->toBe('3 households, lived in for 31, 11 and 11 days of 184: 24 h a household for the whole period, so 6.91 h at $25')
        ->and($line->hours)->toBe(6.91)
        ->and($line->amount)->toBe(172.75);

    $two = odLot()->person(1)->person(2)
        ->stay(1, 10, 'tenant', '2026-07-01', '2026-07-11', 1)
        ->stay(2, 10, 'tenant', '2026-07-01', '2026-07-11', 2);
    expect($calc->shortfall($calc->overview($two->build()))[0]->hours)->toBe(2.87);
});

it('says on the shortfall line what was counted', function () {
    $f = odLot()->person(1)->person(2)
        ->stay(1, 10, 'tenant', '2020-01-01', null, 1)
        ->stay(2, 10, 'tenant', '2026-10-01', null, 2);
    $calc = odCalculator();
    [$line] = $calc->shortfall($calc->overview($f->build()));

    expect($line->reason->kind)->toBe(ShortfallKind::AllHoursOwed)
        ->and([$line->reason->householdDays, $line->reason->periodDays])->toBe([[184, 92], 184])
        ->and($line->hours)->toBe(36.0)
        ->and($line->amount)->toBe(900.0)
        ->and($line->description)->toBe('all hours owed for 2 households, lived in for 184 and 92 days of 184, '.$f->build()->period->label())
        ->and(ObligationWords::shortfall($line->reason))->toBe($line->description);
});
