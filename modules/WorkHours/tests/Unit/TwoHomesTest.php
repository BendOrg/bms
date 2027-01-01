<?php

use Modules\WorkHours\Obligations\LotLine;
use Modules\WorkHours\Obligations\ObligationCalculator;
use Modules\WorkHours\Obligations\ObligationWords;
use Modules\WorkHours\Obligations\PeriodFacts;
use Modules\WorkHours\tests\Unit\FactsBuilder;

// Someone living on two lots at once owes on each, and their hours count once: their own lot first (#446).

/** @param  array<string, mixed>  $overrides */
function thCalculator(array $overrides = []): ObligationCalculator
{
    return new ObligationCalculator(FactsBuilder::rules(array_merge([
        'hoursPerVacantLotPeriod' => 24.0, 'ratePerHour' => 25.0, 'billTo' => 'lot_owner', 'orgBilling' => 'shortfall', 'householdOffset' => true,
    ], $overrides)));
}

/** @return array<int, LotLine> the overview's lines by lot id */
function thLines(PeriodFacts $f, ObligationCalculator $calculator): array
{
    $lines = [];
    foreach ($calculator->overview($f)->lots as $line) {
        $lines[$line->lot->id] = $line;
    }

    return $lines;
}

/** Person 1 owns and lives on lot 5, and is a tenant of organisation 7 on lot 4 with person 2; person 3 is its tenant on lot 3. */
function thOwnerAndTenant(float $done, float $housemate = 27, float $other = 0): FactsBuilder
{
    return FactsBuilder::halfYear()->person(1)->person(2)->person(3)
        ->stay(1, 4, 'tenant', '2015-05-01', null, 31)->stay(1, 5, 'owner', '2021-08-20', null, 40)
        ->stay(2, 4, 'tenant', '2014-05-01', null, 32)->stay(3, 3, 'tenant', '2014-05-01', null, 20)
        ->owner(4, 7, '2009-01-01', null, true)->owner(3, 7, '2009-01-01', null, true)->owner(5, 1, '2021-08-20')
        ->done(1, $done)->done(2, $housemate)->done(3, $other);
}

it('fills the person\'s own lot first and leaves the rest on the other', function () {
    $lines = thLines(thOwnerAndTenant(142)->build(), thCalculator());

    expect([$lines[5]->owed, $lines[5]->done, $lines[5]->short])->toBe([24.0, 24.0, 0.0])
        ->and([$lines[4]->owed, $lines[4]->done, $lines[4]->short])->toBe([48.0, 145.0, 0.0])
        ->and(array_column($lines[4]->people, 'done', 'personId'))->toBe([1 => 118.0, 2 => 27.0]);
});

it('adds up to the hours really done, and says why on each lot', function () {
    $f = thOwnerAndTenant(48.25)->build();
    $lines = thLines($f, thCalculator());
    $done = 0.0;
    foreach ($lines as $line) {
        foreach ($line->people as $person) {
            if ($person->personId === 1) {
                $done += $person->done;
                expect(ObligationWords::notes($person->notes))->toContain('also owed hours in another lot this period');
            }
        }
    }
    expect($done)->toBe(48.25);
});

it('leaves the other lot short when the hours fill only the person\'s own', function () {
    $lines = thLines(thOwnerAndTenant(30, housemate: 24)->build(), thCalculator());

    expect([$lines[5]->done, $lines[5]->short])->toBe([24.0, 0.0])
        ->and($lines[4]->short)->toBe(18.0);
});

it('owes on both lots in My hours too', function () {
    $owed = thCalculator()->myHours(thOwnerAndTenant(30)->build(), 1);

    expect($owed->hours)->toBe(48.0)
        ->and(ObligationWords::notes($owed->notes))->toContain('lives on more than one lot at once, and owes hours on each');
});

it('puts what is over into the organisation\'s pool, for its households that are short', function () {
    // Lot 3 did nothing and owes 24; lot 4 has 142 - 24 - 24 + 3 = 97 to spare.
    $lines = thLines(thOwnerAndTenant(142)->pools(7, '2026-01-01')->build(), thCalculator());
    expect([$lines[3]->short, $lines[4]->short])->toBe([0.0, 0.0]);

    // With 50 done, 2 are left over and the housemate brings 3, so lot 3 is still 19 short.
    $lines = thLines(thOwnerAndTenant(50)->pools(7, '2026-01-01')->build(), thCalculator());
    expect([$lines[3]->short, $lines[4]->short, $lines[5]->short])->toBe([19.0, 0.0, 0.0]);
});

it('does not spend the hours again on an empty lot the person owns as well', function () {
    $f = thOwnerAndTenant(60)->lot(9)->owner(9, 1, '2015-01-01')->build();
    $lines = thLines($f, thCalculator());

    // 24 on lot 5, 24 on lot 4, and the 12 left go to empty lot 9.
    expect([$lines[9]->owed, $lines[9]->done, $lines[9]->short])->toBe([24.0, 12.0, 12.0]);
});

it('fills two lots the person owns neither of in the order they moved in', function () {
    $f = FactsBuilder::halfYear()->person(1)
        ->stay(1, 11, 'tenant', '2019-01-01')->stay(1, 14, 'tenant', '2021-01-01')->done(1, 30)->build();
    $lines = thLines($f, thCalculator());

    expect([$lines[11]->done, $lines[14]->done])->toBe([24.0, 6.0]);
});

it('owes on the second lot only for the days lived there', function () {
    $f = FactsBuilder::halfYear()->person(1)
        ->stay(1, 10, 'tenant', '2020-01-01')->stay(1, 20, 'owner', '2026-10-01')->owner(20, 1, '2026-10-01')->done(1, 20)->build();
    $lines = thLines($f, thCalculator());

    expect([$lines[20]->owed, $lines[20]->done])->toBe([12.0, 12.0])
        ->and([$lines[10]->owed, $lines[10]->done])->toBe([24.0, 8.0]);
});
