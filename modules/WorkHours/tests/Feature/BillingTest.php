<?php

use Carbon\CarbonImmutable;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Models\CurrencyChoice;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\OrgDeal;
use Modules\WorkHours\Models\PeriodBill;
use Tests\Support\WorkHoursRulesFixture;

// Work hours billing: one total per payer, the alternative currency with *, and what organisations invoice (#467).

beforeEach(function () {
    WorkHoursRulesFixture::save(['wh.billing_on' => 'yes', 'wh.hours_per_period' => '24', 'wh.rate_per_hour' => '25', 'wh.org_rate' => '',
        'wh.org_billing' => 'all_hours', 'wh.org_passon' => 'worked', 'wh.org_passon_to' => 'Made-up Group']);
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
});

/** A lot of $owner's with one tenant who did $hours from July to December 2026. */
function wbLot(string $lotNo, Contact $owner, int $hours, ?string $currency = null): LotOwner
{
    $lot = Lot::factory()->create(['lot_no' => $lotNo]);
    $ownership = LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $owner->id, 'owned_from' => '2010-01-01', 'receives_invoice' => true]);
    $tenant = Contact::factory()->create(['first_name' => "Tenant {$lotNo}", 'last_name' => 'Madeup']);
    Occupancy::factory()->create(['contact_id' => $tenant->id, 'household_id' => Household::factory()->create(['lot_id' => $lot->id])->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);
    for ($n = 0; $n < intdiv($hours, 2); $n++) {
        Entry::factory()->create(['worker_contact_id' => $tenant->id, 'credit_contact_id' => $tenant->id, 'work_date' => CarbonImmutable::parse('2026-07-02')->addDays($n)->toDateString(), 'hours' => 2]);
    }
    if ($currency !== null) {
        CurrencyChoice::factory()->create(['lot_owner_id' => $ownership->id, 'currency' => $currency, 'effective_from' => '2026-01-01']);
    }

    return $ownership;
}

function wbOwner(string $first): Contact
{
    return Contact::factory()->create(['first_name' => $first, 'last_name' => 'Owner']);
}

function wbUser(string $group = 'finance-team'): Contact
{
    return Contact::factory()->inGroup($group)->create();
}

it('puts all lots of one payer together with the total, payers by name', function () {
    $zoe = wbOwner('Zoe');
    wbLot('10', $zoe, 20);
    wbLot('9', $zoe, 14);
    wbLot('1', wbOwner('Abe'), 4);

    $html = (string) $this->actingAs(wbUser())->get('/work-hours/periods/2026-07-01/billing')->assertOk()
        ->assertSeeTextInOrder(['Abe Owner', '20 h, $500.00', 'Lot 1', 'Work hours short, Jul 2026 – Dec 2026: Tenant 1 Madeup 20 h', '$500.00',
            'Zoe Owner', '14 h, $350.00', 'Lot 9', '10', '$250.00', 'Lot 10', '4', '$100.00', 'To invoice', '14', '$350.00', 'In all: $850.00'])
        ->assertDontSeeText('not in dollars')->assertSeeText('"Not recorded" counts as dollars.')->assertSee('Nothing is passed on for this period.')
        ->getContent();
    expect(substr_count($html, 'Invoice for Zoe Owner'))->toBe(1);
});

it('keeps two payers of the same name apart', function () {
    wbLot('1', wbOwner('Sam'), 20);
    wbLot('2', wbOwner('Sam'), 14);

    expect(substr_count((string) $this->actingAs(wbUser())->get('/work-hours/periods/2026-07-01/billing')->getContent(), 'Invoice for Sam Owner'))->toBe(2);
});

it('writes the alternative currency with * instead of $ on every page, and never adds it to the dollars', function () {
    $zoe = wbOwner('Zoe');
    wbLot('1', $zoe, 20, 'alternative');
    wbLot('2', $zoe, 14, 'dollars');
    wbLot('3', wbOwner('Abe'), 4, 'alternative');
    $this->actingAs(wbUser());

    $this->get('/work-hours/periods/2026-07-01/billing')->assertOk()
        ->assertSeeText('* is an amount in Sapphs, not in dollars.')
        ->assertSeeTextInOrder(['Abe Owner', '*500.00', 'Lot 3', 'Sapphs', '*500.00', 'Zoe Owner', '$250.00 + *100.00', 'Lot 1', '*100.00', 'Lot 2', '$250.00', 'In all: $250.00 + *600.00'])
        ->assertDontSeeText('$500.00')->assertDontSeeText('$100.00');
    $this->get('/work-hours/periods/2026-07-01/billing')->assertDontSeeText('counts as dollars');
    $this->get('/work-hours/periods/2026-07-01/shortfall')->assertOk()->assertSeeText('* is an amount in Sapphs, not in dollars.')
        ->assertSeeTextInOrder(['Lot 1', '*100.00', 'Lot 2', '$250.00', 'Lot 3', '*500.00', 'Total', '$250.00 + *600.00'])->assertDontSeeText('$500.00');
    $this->get('/work-hours/periods/2026-07-01')->assertOk()->assertSeeText('* is an amount in Sapphs, not in dollars.')
        ->assertSeeTextInOrder(['To invoice', '$250.00', '*600.00', 'Lot 1', '*100.00', 'Lot 2', '$250.00', 'Lot 3', '*500.00'])->assertDontSeeText('$500.00');
});

it('lists what an organisation may invoice Bend for the hours worked on lots with the deal', function () {
    $org = Contact::factory()->organisation('Made-up Housing')->create();
    OrgDeal::factory()->create(['contact_id' => $org->id, 'from_date' => '2026-07-01', 'pools' => true]);
    wbLot('4', $org, 30);
    wbLot('3', $org, 4);
    wbLot('1', wbOwner('Abe'), 24);

    // It pays 24 h for each lot. 6 h over on lot 4 count for lot 3, so 10 and 24 of them were worked.
    $this->actingAs(wbUser())->get('/work-hours/periods/2026-07-01/billing')->assertOk()
        ->assertSeeTextInOrder(['Bend invoices', 'Made-up Housing', '48 h, $1,200.00', 'Organisations invoice Bend', 'Made-up Group', '34 h, $850.00',
            'Lot 3', 'Made-up Housing', '10', '$250.00', 'Lot 4', 'Made-up Housing', '24', '$600.00', 'To invoice to Bend', '34', '$850.00'])
        ->assertDontSeeText('Abe Owner');
});

it('opens on the last period that ended, and warns while a period still runs', function () {
    wbLot('1', wbOwner('Abe'), 4);
    $this->actingAs(wbUser());

    $this->get('/work-hours/billing')->assertRedirect('/work-hours/periods/2026-07-01/billing');
    $this->get('/work-hours/periods/2026-07-01/billing')->assertDontSee('so these figures still change');
    $this->get('/work-hours/periods/2027-01-01/billing')->assertSee('This period runs until 30 June 2027, so these figures still change.');
});

it('is for the Finance Team and the Admin Team only', function () {
    foreach (['finance-team', 'admin-team'] as $group) {
        $this->actingAs(wbUser($group))->get('/work-hours/periods/2026-07-01/billing')->assertOk()->assertSee('href="/work-hours/billing"', false);
        $this->get('/work-hours/periods/2026-07-01')->assertSee('/work-hours/periods/2026-07-01/billing', false);
    }
    foreach (['bookkeepers', 'auditors', 'residents', 'convenors'] as $group) {
        $this->actingAs(wbUser($group))->get('/work-hours/periods/2026-07-01/billing')->assertForbidden();
        $this->get('/work-hours/billing')->assertForbidden();
    }
    $this->actingAs(wbUser('bookkeepers'))->get('/work-hours/periods/2026-07-01')->assertOk()->assertDontSee('/billing', false);
});

it('marks the period billed from here and comes back here, with the billed amounts in their own currency', function () {
    wbLot('1', wbOwner('Abe'), 4, 'alternative');
    $this->actingAs(wbUser());

    $this->post('/work-hours/periods/2026-07-01/bill', ['page' => 'billing'])->assertRedirect('/work-hours/periods/2026-07-01/billing');
    $this->get('/work-hours/periods/2026-07-01/billing')->assertOk()->assertSeeText('20 h, *500.00. The period')->assertDontSeeText('$500.00');
    $this->post('/work-hours/period-bills/'.PeriodBill::query()->sole()->id.'/withdraw', ['reason' => 'Made-up', 'page' => 'billing'])
        ->assertRedirect('/work-hours/periods/2026-07-01/billing');
});

it('shows no amounts while billing is off', function () {
    WorkHoursRulesFixture::save(['wh.billing_on' => 'no'], '2026-07-01');
    wbLot('1', wbOwner('Abe'), 4);

    $this->actingAs(wbUser())->get('/work-hours/periods/2026-07-01/billing')->assertOk()->assertSee('Billing is switched off')->assertDontSee('$')->assertDontSee('Abe Owner');
});
