<?php

use Modules\WorkHours\Obligations\LotLine;
use Modules\WorkHours\Obligations\Note;
use Modules\WorkHours\Obligations\NoteKind;
use Modules\WorkHours\Obligations\ObligationCalculator;
use Modules\WorkHours\Obligations\PeriodOverview;
use Modules\WorkHours\tests\Unit\FactsBuilder;

/*
 * An organisation with the deal that pays for all hours (#448, ruled 1 Jan 2027): it pays 24 h for every
 * household, and Bend passes on the hours worked. What a household did over its 24 h fills up the
 * organisation's other households, lowest lot number first. 24 h a period at $25.
 */

/** @param  array<string, mixed>  $overrides */
function swCalculator(array $overrides = []): ObligationCalculator
{
    return new ObligationCalculator(FactsBuilder::rules(array_merge([
        'hoursPerPeriod' => 24.0, 'ratePerHour' => 25.0, 'orgBilling' => 'all_hours', 'orgPassOn' => 'worked', 'orgPassOnTo' => 'BENCH', 'householdOffset' => true,
    ], $overrides)));
}

/**
 * Organisation 100 owns the lots all along, each with one person in each of its households all period.
 *
 * @param  array<int, list<float>>  $done  lot id => hours done, one per household
 */
function swOrg(array $done, bool $pools = true): FactsBuilder
{
    $b = FactsBuilder::halfYear();
    $person = 0;
    foreach ($done as $lot => $households) {
        $b->owner($lot, 100, '2010-01-01', null, true);
        foreach ($households as $n => $hours) {
            $person++;
            $b->person($person)->stay($person, $lot, 'tenant', '2020-01-01', null, $lot * 10 + $n)->done($person, $hours);
        }
    }

    return $pools ? $b->pools(100, '2026-07-01') : $b;
}

/** @return array<string, float> pass-on by lot number */
function swPassOn(PeriodOverview $o): array
{
    return array_combine(array_map(fn (LotLine $l): string => $l->lot->lotNo, $o->lots), array_map(fn (LotLine $l): float => $l->passOn, $o->lots));
}

/** @return list<string> */
function swWords(PeriodOverview $o, string $lotNo): array
{
    foreach ($o->lots as $line) {
        if ($line->lot->lotNo === $lotNo) {
            return array_values(array_map(fn (Note $n): string => $n->words(), array_filter($line->notes, fn (Note $n): bool => $n->kind === NoteKind::OrganisationSharedWork)));
        }
    }

    return [];
}

it('fills up the lowest lot number first with the hours over, until they are used up', function () {
    // Lot 4: 99 and 1 h, so 75 h over. Lot 3 misses 23, lot 4 23, lot 6 48; 29 h are left for lot 6.
    $o = swCalculator()->overview(swOrg([6 => [0, 0], 4 => [99, 1], 3 => [1, 24]])->build());

    expect(swPassOn($o))->toBe(['6' => 29 * 25.0, '4' => 1200.0, '3' => 1200.0])
        ->and(array_sum(swPassOn($o)))->toBe(125 * 25.0);
});

it('passes on only the hours worked when there are not enough to go round', function () {
    $o = swCalculator()->overview(swOrg([3 => [1, 24], 4 => [34, 1]])->build());

    // 10 h over, all to lot 3: 35 h there, 25 h on lot 4.
    expect(swPassOn($o))->toBe(['3' => 875.0, '4' => 625.0]);
});

it('never passes on more than the organisation pays', function () {
    $o = swCalculator()->overview(swOrg([3 => [200, 24], 4 => [99, 1]])->build());

    expect(swPassOn($o))->toBe(['3' => 1200.0, '4' => 1200.0]);
});

it('leaves what the organisation pays alone, and nobody short', function () {
    $o = swCalculator()->overview(swOrg([3 => [1, 24], 4 => [99, 1]])->build());

    expect(array_map(fn (LotLine $l): float => $l->amount, $o->lots))->toBe([1200.0, 1200.0])
        ->and(array_map(fn (LotLine $l): float => $l->short, $o->lots))->toBe([0.0, 0.0]);
});

it('takes the lots in the order of their numbers, 10 after 9', function () {
    $o = swCalculator()->overview(swOrg([10 => [0], 9 => [0], 11 => [40]])->build());

    expect(swPassOn($o))->toBe(['10' => 0.0, '9' => 400.0, '11' => 600.0]);
});

it('says on each lot how many hours are its own and how many came from other households', function () {
    $o = swCalculator()->overview(swOrg([3 => [1, 24], 4 => [99, 1], 6 => [24, 24]])->build());

    expect(swWords($o, '3'))->toBe(['Hours shared under the organisation\'s deal (from 1 July 2026): 25 h of the households\' own count here, and 23 h over from other households, so 48 of 48 h count as worked.'])
        ->and(swWords($o, '6'))->toBe(['Hours shared under the organisation\'s deal (from 1 July 2026): 48 h of the households\' own count here, so 48 of 48 h count as worked.']);
});

it('counts a household for the days someone lived there', function () {
    // Lot 3's one household is lived in from 1 October: 92 of 184 days, so 12 h.
    $f = FactsBuilder::halfYear()->person(1)->person(2)
        ->stay(1, 3, 'tenant', '2026-10-01', null, 30)->stay(2, 4, 'tenant', '2020-01-01', null, 40)
        ->owner(3, 100, '2010-01-01', null, true)->owner(4, 100, '2010-01-01', null, true)
        ->done(1, 2)->done(2, 60)->pools(100, '2026-07-01');

    expect(swPassOn(swCalculator()->overview($f->build())))->toBe(['3' => 300.0, '4' => 600.0]);
});

it('counts the hours of someone who owes nothing as hours to spare', function () {
    foreach ([true, false] as $offset) {
        $f = swOrg([3 => [0], 4 => [0]])->person(9)->stay(9, 4, 'visitor', '2020-01-01', null, 49)->done(9, 10);
        expect(swPassOn(swCalculator(['householdOffset' => $offset])->overview($f->build())))->toBe(['3' => 250.0, '4' => 0.0]);
    }
});

it('bills an organisation without the deal for missing hours only and passes nothing on, and changes nothing for the other pass-on settings (#451)', function () {
    $done = [3 => [1, 24], 4 => [99, 1]];

    expect(swPassOn(swCalculator()->overview(swOrg($done, false)->build())))->toBe(['3' => 0.0, '4' => 0.0])
        ->and(swPassOn(swCalculator(['orgPassOn' => 'received'])->overview(swOrg($done)->build())))->toBe(['3' => 1200.0, '4' => 1200.0])
        ->and(swPassOn(swCalculator(['orgPassOn' => 'none'])->overview(swOrg($done)->build())))->toBe(['3' => 0.0, '4' => 0.0])
        ->and(swPassOn(swCalculator(['billingOn' => false])->overview(swOrg($done)->build())))->toBe(['3' => 0.0, '4' => 0.0]);
});

it('bills an organisation by its own arrangement (#451)', function (string $policy, string $arrangement, array $expected) {
    $done = [3 => [1, 24], 4 => [99, 1]];
    $calc = swCalculator(['orgBilling' => $policy]);
    $facts = swOrg($done, $arrangement === 'deal');
    $o = $calc->overview(($arrangement === 'exempt' ? $facts->exempts(100, '2010-01-01') : $facts)->build());

    expect(array_map(fn ($line) => [$line->amount, $line->short, $line->passOn], $o->lots))->toBe($expected)
        ->and((float) array_sum(array_map(fn ($line) => $line->amount, $calc->shortfall($o))))->toBe((float) array_sum(array_column($expected, 0)));
})->with([
    'missing hours' => ['all_hours', 'missing', [[575.0, 23.0, 0.0], [575.0, 23.0, 0.0]]],
    'the deal' => ['all_hours', 'deal', [[1200.0, 0.0, 1200.0], [1200.0, 0.0, 1200.0]]],
    'exempt' => ['all_hours', 'exempt', [[0.0, 0.0, 0.0], [0.0, 0.0, 0.0]]],
    'exempt where the policy bills hours not worked' => ['shortfall', 'exempt', [[0.0, 0.0, 0.0], [0.0, 0.0, 0.0]]],
    'exempt where the policy bills the residents' => ['residents', 'exempt', [[0.0, 0.0, 0.0], [0.0, 0.0, 0.0]]],
]);

it('says on the lot which arrangement decided the bill (#451)', function () {
    $words = fn (FactsBuilder $f): array => array_map(fn ($n) => $n->words(), swCalculator()->overview($f->build())->lots[0]->notes);

    expect($words(swOrg([3 => [1]], false)))->toBe(['the organisation has no work hours deal, so it pays for hours not worked'])
        ->and($words(swOrg([3 => [1]], false)->exempts(100, '2010-01-01')))->toBe(['the organisation is exempt from paying for work hours'])
        ->and($words(swOrg([3 => [1]]))[0])->toBe('the organisation pays for all hours owed (policy setting)');
});
