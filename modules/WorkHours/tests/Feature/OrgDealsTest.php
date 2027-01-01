<?php

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Models\OrgDeal;
use Modules\WorkHours\Models\PeriodBill;
use Modules\WorkHours\Obligations\OrgArrangement;
use Modules\WorkHours\Obligations\OrgDeals;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
});

function odealDay(string $date): CarbonImmutable
{
    return CarbonImmutable::parse($date);
}

function odealOrg(): Contact
{
    return Contact::factory()->organisation()->create();
}

function odealDeal(Contact $org, string $from, bool $pools): OrgDeal
{
    return OrgDeal::factory()->create(['contact_id' => $org->id, 'from_date' => $from, 'pools' => $pools]);
}

function odealBilled(string $start, string $end): PeriodBill
{
    $bill = new PeriodBill;
    $bill->period_start = $start;
    $bill->period_end = $end;
    $bill->hours = 0;
    $bill->amount = 0;
    $bill->billed_by = Contact::factory()->create()->id;
    $bill->save();

    return $bill;
}

/** @return array<string, list<string>> */
function odealErrors(Closure $do): array
{
    try {
        $do();
    } catch (ValidationException $e) {
        return $e->errors();
    }

    return [];
}

it('finds an organisation pooling only from the date of a current yes in force', function () {
    $org = odealOrg();
    expect(OrgDeals::poolingOn(odealDay('2027-01-01'), [$org->id]))->toBe([]);

    odealDeal($org, '2027-01-01', true);
    expect(OrgDeals::poolingOn(odealDay('2026-12-31'), [$org->id]))->toBe([])
        ->and(OrgDeals::poolingOn(odealDay('2027-01-01'), [$org->id])[$org->id]->toDateString())->toBe('2027-01-01')
        ->and(OrgDeals::poolingOn(odealDay('2028-01-01'), [$org->id]))->toHaveKey($org->id);

    odealDeal($org, '2027-07-01', false);
    expect(OrgDeals::poolingOn(odealDay('2027-06-30'), [$org->id]))->toHaveKey($org->id)
        ->and(OrgDeals::poolingOn(odealDay('2027-07-01'), [$org->id]))->toBe([]);
});

it('reports each pooling organisation apart and ignores contacts not asked for', function () {
    $a = odealOrg();
    $b = odealOrg();
    $c = odealOrg();
    odealDeal($a, '2027-01-01', true);
    odealDeal($b, '2027-02-01', true);
    odealDeal($c, '2027-01-01', true);

    $found = OrgDeals::poolingOn(odealDay('2027-03-01'), [$a->id, $b->id]);

    expect(array_keys($found))->toEqualCanonicalizing([$a->id, $b->id])
        ->and($found[$b->id]->toDateString())->toBe('2027-02-01')
        ->and(OrgDeals::poolingOn(odealDay('2027-03-01'), []))->toBe([]);
});

it('ignores a withdrawn row', function () {
    $org = odealOrg();
    $yes = odealDeal($org, '2027-01-01', true);
    $yes->withdrawn_at = now();
    $yes->save();
    expect(OrgDeals::poolingOn(odealDay('2027-03-01'), [$org->id]))->toBe([]);

    $no = odealDeal($org, '2027-02-01', false);
    $yes2 = odealDeal($org, '2027-01-15', true);
    $no->withdrawn_at = now();
    $no->save();
    expect(OrgDeals::poolingOn(odealDay('2027-03-01'), [$org->id]))->toHaveKey($org->id);
});

it('lets the higher id win when two rows start on one date', function () {
    $org = odealOrg();
    odealDeal($org, '2027-01-01', true);
    odealDeal($org, '2027-01-01', false);
    expect(OrgDeals::poolingOn(odealDay('2027-03-01'), [$org->id]))->toBe([]);

    $other = odealOrg();
    odealDeal($other, '2027-01-01', false);
    odealDeal($other, '2027-01-01', true);
    expect(OrgDeals::poolingOn(odealDay('2027-03-01'), [$other->id]))->toHaveKey($other->id);
});

it('adds a deal, audited once, with the notes kept', function () {
    $org = odealOrg();
    $by = Contact::factory()->create();

    $deal = app(OrgDeals::class)->add($by, $org, odealDay('2027-01-01'), OrgArrangement::Deal, 'CC 3 Dec 2026', 'Trust board agreed');

    expect($deal->contact_id)->toBe($org->id)->and($deal->pools)->toBeTrue()->and($deal->created_by)->toBe($by->id)
        ->and($deal->decision_ref)->toBe('CC 3 Dec 2026')->and($deal->notes)->toBe('Trust board agreed')
        ->and(AuditEntry::where('action', 'create')->where('subject_type', $deal->getMorphClass())->count())->toBe(1);
});

it('refuses a deal for a person', function () {
    $person = Contact::factory()->create(['organisation_name' => null]);

    $errors = odealErrors(fn () => app(OrgDeals::class)->add($person, $person, odealDay('2027-01-01'), OrgArrangement::Deal, 'CC', null));

    expect($errors['contact_id'][0])->toBe('Only an organisation can have a work hours deal.')
        ->and(OrgDeal::count())->toBe(0);
});

it('refuses an empty decision', function () {
    $errors = odealErrors(fn () => app(OrgDeals::class)->add(Contact::factory()->create(), odealOrg(), odealDay('2027-01-01'), OrgArrangement::Deal, '  ', null));

    expect($errors)->toHaveKey('decision_ref')->and(OrgDeal::count())->toBe(0);
});

it('refuses a start on or before the end of a billed period and accepts one after it', function () {
    $org = odealOrg();
    $by = Contact::factory()->create();
    $bill = odealBilled('2026-07-01', '2026-12-31');
    $deals = app(OrgDeals::class);

    foreach (['2026-12-31', '2026-10-01'] as $from) {
        $errors = odealErrors(fn () => $deals->add($by, $org, odealDay($from), OrgArrangement::Deal, 'CC', null));
        expect($errors['from_date'][0])->toContain('was marked billed on '.$bill->created_at->format('j F Y'));
    }
    expect(OrgDeal::count())->toBe(0);

    $deals->add($by, $org, odealDay('2027-01-01'), OrgArrangement::Deal, 'CC', null);
    expect(OrgDeal::count())->toBe(1);
});

it('withdraws a deal with a reason, audited', function () {
    $org = odealOrg();
    $by = Contact::factory()->create();
    $deal = odealDeal($org, '2027-01-01', true);

    app(OrgDeals::class)->withdraw($by, $deal, 'Entered by mistake');

    $deal->refresh();
    expect($deal->withdrawn_at)->not->toBeNull()->and($deal->withdrawn_by)->toBe($by->id)
        ->and($deal->withdrawal_reason)->toBe('Entered by mistake')
        ->and(AuditEntry::where('action', 'update')->where('subject_type', $deal->getMorphClass())->count())->toBe(1)
        ->and(OrgDeals::poolingOn(odealDay('2027-03-01'), [$org->id]))->toBe([]);
});

it('refuses to withdraw without a reason', function () {
    $deal = odealDeal(odealOrg(), '2027-01-01', true);

    $errors = odealErrors(fn () => app(OrgDeals::class)->withdraw(Contact::factory()->create(), $deal, ' '));

    expect($errors)->toHaveKey('reason')->and($deal->refresh()->withdrawn_at)->toBeNull();
});

it('refuses to withdraw a deal that starts on or before the end of a billed period', function () {
    $deal = odealDeal(odealOrg(), '2026-12-31', true);
    odealBilled('2026-07-01', '2026-12-31');

    $errors = odealErrors(fn () => app(OrgDeals::class)->withdraw(Contact::factory()->create(), $deal, 'Mistake'));

    // Keyed to the reason, the one field of the withdraw pop-up, so the reopened pop-up shows it.
    expect($errors)->toHaveKey('reason')->not->toHaveKey('from_date')
        ->and($errors['reason'][0])->toStartWith('Withdrawing this deal would change the period 1 July 2026 to 31 December 2026')
        ->and($deal->refresh()->withdrawn_at)->toBeNull();
});

it('refuses to withdraw a deal twice, keeping the first withdrawal', function () {
    $deal = odealDeal(odealOrg(), '2027-01-01', true);
    $first = Contact::factory()->create();
    app(OrgDeals::class)->withdraw($first, $deal, 'Entered by mistake');

    // A stale copy of the page still holds the deal as it was before the first withdrawal.
    $stale = OrgDeal::query()->find($deal->id);
    $stale->withdrawn_at = null;
    $errors = odealErrors(fn () => app(OrgDeals::class)->withdraw(Contact::factory()->create(), $stale, 'Second click'));

    expect($errors['reason'][0])->toBe('This change was already withdrawn.');
    $deal->refresh();
    expect($deal->withdrawn_by)->toBe($first->id)->and($deal->withdrawal_reason)->toBe('Entered by mistake');
});

it('records an exemption, which ends the deal and is ended by the next change (#451)', function () {
    $org = odealOrg();
    $deals = app(OrgDeals::class);
    $by = Contact::factory()->create();
    $deals->add($by, $org, odealDay('2027-01-01'), OrgArrangement::Deal, 'CC 1', null);
    $deals->add($by, $org, odealDay('2027-07-01'), OrgArrangement::Exempt, 'CC 2', null);
    $deals->add($by, $org, odealDay('2028-01-01'), OrgArrangement::MissingHours, 'CC 3', null);

    $on = fn (string $day): OrgArrangement => OrgDeals::inForceOn(odealDay($day), [$org->id])[$org->id]->arrangement();
    expect([$on('2027-06-30'), $on('2027-07-01'), $on('2028-01-01')])->toBe([OrgArrangement::Deal, OrgArrangement::Exempt, OrgArrangement::MissingHours])
        ->and(OrgDeals::poolingOn(odealDay('2027-07-01'), [$org->id]))->toBe([]);
});
