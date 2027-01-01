<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\AccessGroupAbility;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\OrgDeal;
use Modules\WorkHours\Models\PeriodBill;
use Modules\WorkHours\Obligations\OrgDeals;
use Tests\Support\WorkHoursRulesFixture;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
});

function odpOrg(): Contact
{
    return Contact::factory()->organisation()->create();
}

function odpAs(string $group): Contact
{
    $user = Contact::factory()->inGroup($group)->create();
    test()->actingAs($user);

    return $user;
}

function odpPage(Contact $contact): string
{
    return test()->get(route('register.contacts.show', $contact->id, false))->assertOk()->getContent();
}

it('shows an organisation\'s deal section to a holder of view-wh-periods, newest first', function () {
    odpAs('auditors');
    $org = odpOrg();
    OrgDeal::factory()->create(['contact_id' => $org->id, 'from_date' => '2027-01-01', 'pools' => true, 'decision_ref' => 'Made-up first']);
    OrgDeal::factory()->create(['contact_id' => $org->id, 'from_date' => '2026-07-01', 'pools' => false, 'decision_ref' => 'Made-up older']);

    $html = odpPage($org);
    expect($html)->toContain('Work hours deal')->and($html)->toContain('Has the deal: pays as the policy says for organisations')->toContain(', since')
        ->and(strpos($html, 'Made-up first'))->toBeLessThan(strpos($html, 'Made-up older'));
});

it('says it pays for missing hours only when nothing is recorded', function () {
    odpAs('auditors');
    $org = odpOrg();

    expect(odpPage($org))->toContain('Work hours deal')->toContain('Pays for missing hours only, like any lot owner');
});

it('never shows the section on a person\'s page, or to a viewer without view-wh-periods', function () {
    odpAs('finance-team');
    expect(odpPage(Contact::factory()->create()))->not->toContain('Work hours deal');

    // Every starter group that sees contacts also sees the period pages (#417): use a group that sees the register and contacts only.
    $org = odpOrg();
    $group = AccessGroup::factory()->create();
    foreach (['view-register', 'view-contacts'] as $ability) {
        AccessGroupAbility::factory()->create(['access_group_id' => $group->id, 'ability' => $ability]);
    }
    odpAs($group->key);
    expect(odpPage($org))->not->toContain('Work hours deal');
});

it('shows the buttons only with manage-wh-org-deals, Withdraw last in its row', function () {
    $org = odpOrg();
    OrgDeal::factory()->create(['contact_id' => $org->id, 'decision_ref' => 'Made-up one']);

    odpAs('auditors');
    expect(odpPage($org))->not->toContain('Add a change')->not->toContain('data-dialog-open="withdraw-org-deal');

    odpAs('finance-team');
    $html = odpPage($org);
    expect($html)->toContain('Add a change')->toContain('data-dialog-open="withdraw-org-deal-')
        ->and(Str::between($html, '<dialog id="add-org-deal"', '</dialog>'))->toContain('A change applies from the first period that starts on or after this date.');
});

it('refuses the store route without the ability and records a row with it', function () {
    $org = odpOrg();
    $payload = ['contact_id' => $org->id, 'from_date' => '2027-07-01', 'arrangement' => 'deal', 'decision_ref' => 'CC 3 Mar 2027', 'notes' => 'Made-up note'];

    odpAs('auditors');
    $this->post(route('wh.org-deals.store', [], false), $payload)->assertForbidden();

    $user = odpAs('finance-team');
    $this->post(route('wh.org-deals.store', [], false), $payload)
        ->assertRedirect(route('register.contacts.show', $org->id, false))->assertSessionHas('status');

    $deal = OrgDeal::query()->sole();
    expect($deal->contact_id)->toBe($org->id)->and($deal->pools)->toBeTrue()->and($deal->created_by)->toBe($user->id)
        ->and($deal->decision_ref)->toBe('CC 3 Mar 2027');
});

it('returns a refused save with errors and the dialog name', function () {
    $org = odpOrg();
    odpAs('finance-team');

    $this->from(route('register.contacts.show', $org->id, false))
        ->post(route('wh.org-deals.store', [], false), ['contact_id' => $org->id, 'from_date' => '2027-07-01', 'arrangement' => 'deal', 'decision_ref' => '', 'dialog' => 'add-org-deal'])
        ->assertRedirect(route('register.contacts.show', $org->id, false))
        ->assertSessionHasErrors('decision_ref')->assertSessionHasInput('dialog', 'add-org-deal');

    $bill = new PeriodBill;
    $bill->period_start = '2026-07-01';
    $bill->period_end = '2026-12-31';
    $bill->hours = 0;
    $bill->amount = 0;
    $bill->billed_by = Contact::factory()->create()->id;
    $bill->save();

    $this->from(route('register.contacts.show', $org->id, false))
        ->post(route('wh.org-deals.store', [], false), ['contact_id' => $org->id, 'from_date' => '2026-12-01', 'arrangement' => 'deal', 'decision_ref' => 'CC 1', 'dialog' => 'add-org-deal'])
        ->assertSessionHasErrors('from_date');
    expect(OrgDeal::query()->count())->toBe(0);
});

it('checks the lengths of the decision, the note and the reason', function () {
    $org = odpOrg();
    odpAs('finance-team');
    $this->post(route('wh.org-deals.store', [], false), ['contact_id' => $org->id, 'from_date' => '2027-07-01', 'arrangement' => 'deal', 'decision_ref' => str_repeat('a', 81), 'notes' => str_repeat('b', 501)])
        ->assertSessionHasErrors(['decision_ref', 'notes']);
    $deal = OrgDeal::factory()->create(['contact_id' => $org->id]);
    $this->post(route('wh.org-deals.withdraw', $deal->id, false), ['reason' => str_repeat('c', 256)])->assertSessionHasErrors('reason');
});

it('withdraws a row with a reason, and refuses without one or twice', function () {
    $org = odpOrg();
    $deal = OrgDeal::factory()->create(['contact_id' => $org->id, 'from_date' => '2027-07-01']);

    odpAs('auditors');
    $this->post(route('wh.org-deals.withdraw', $deal->id, false), ['reason' => 'Typo'])->assertForbidden();

    odpAs('finance-team');
    $this->post(route('wh.org-deals.withdraw', $deal->id, false), ['reason' => ''])->assertSessionHasErrors('reason');
    $this->post(route('wh.org-deals.withdraw', $deal->id, false), ['reason' => 'Typed the wrong date', 'dialog' => 'x'])
        ->assertRedirect(route('register.contacts.show', $org->id, false))->assertSessionHas('status');
    expect($deal->fresh()->withdrawn_at)->not->toBeNull()->and($deal->fresh()->withdrawal_reason)->toBe('Typed the wrong date');
    $this->post(route('wh.org-deals.withdraw', $deal->id, false), ['reason' => 'Again'])->assertSessionHasErrors('reason');
});

it('reopens the withdraw pop-up with the error when the deal starts in a billed period', function () {
    $org = odpOrg();
    $deal = OrgDeal::factory()->create(['contact_id' => $org->id, 'from_date' => '2026-12-01']);
    $bill = new PeriodBill;
    $bill->period_start = '2026-07-01';
    $bill->period_end = '2026-12-31';
    $bill->hours = 0;
    $bill->amount = 0;
    $bill->billed_by = Contact::factory()->create()->id;
    $bill->save();
    odpAs('finance-team');

    $id = 'withdraw-org-deal-'.$deal->id;
    $html = $this->followingRedirects()->from(route('register.contacts.show', $org->id, false))
        ->post(route('wh.org-deals.withdraw', $deal->id, false), ['reason' => 'Typed the wrong date', 'dialog' => $id])
        ->assertOk()->assertSee("<dialog id=\"{$id}\" data-open-on-load", false)->getContent();

    expect(Str::between($html, "<dialog id=\"{$id}\"", '</dialog>'))->toContain('Withdrawing this deal would change the period 1 July 2026 to 31 December 2026')
        ->and($deal->fresh()->withdrawn_at)->toBeNull();
});

it('gives manage-wh-org-deals to the starter groups that bill periods, never the Auditors', function () {
    foreach (['finance-team', 'bookkeepers'] as $group) {
        expect(Contact::factory()->inGroup($group)->create()->can('manage-wh-org-deals'))->toBeTrue();
    }
    expect(Contact::factory()->inGroup('auditors')->create()->can('manage-wh-org-deals'))->toBeFalse();
});

it('lets a system admin make an owner with a log-in an organisation and record its deal, from the form to the pool (#447)', function () {
    $owner = Contact::factory()->create(['first_name' => 'Made-up Housing', 'last_name' => 'Madeup']);
    $this->actingAs(Contact::factory()->systemAdmin()->create());

    $this->patch("/contacts/{$owner->id}/edit", ['organisation_name' => 'Made-up Housing', 'first_name' => 'Jo', 'last_name' => 'Madeup', 'email' => $owner->email])->assertSessionHasNoErrors();
    expect(odpPage($owner->fresh()))->toContain('Work hours deal')->toContain('Pays for missing hours only, like any lot owner');

    $this->post(route('wh.org-deals.store', [], false), ['contact_id' => $owner->id, 'from_date' => '2027-01-01', 'arrangement' => 'deal', 'decision_ref' => 'Made-up decision'])->assertSessionHasNoErrors();
    expect(OrgDeals::poolingOn(CarbonImmutable::parse('2027-01-01'), [$owner->id]))->toHaveKey($owner->id);
});

it('shows on the overview what an organisation pays and what is passed on, its households\' spare hours shared (#448)', function () {
    WorkHoursRulesFixture::save(['wh.billing_on' => 'yes', 'wh.org_billing' => 'all_hours', 'wh.org_passon' => 'worked', 'wh.org_passon_to' => 'Made-up Group', 'wh.hours_per_period' => '24', 'wh.rate_per_hour' => '25', 'wh.org_rate' => '']);
    $org = odpOrg();
    OrgDeal::factory()->create(['contact_id' => $org->id, 'from_date' => '2026-07-01', 'pools' => true]);
    foreach (['3' => 4, '4' => 30] as $lotNo => $hours) {
        $lot = Lot::factory()->create(['lot_no' => (string) $lotNo]);
        LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $org->id, 'owned_from' => '2010-01-01', 'receives_invoice' => true]);
        $tenant = Contact::factory()->create();
        Occupancy::factory()->create(['contact_id' => $tenant->id, 'household_id' => Household::factory()->create(['lot_id' => $lot->id])->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);
        foreach (array_fill(0, intdiv($hours, 2), 2) as $n => $part) {
            Entry::factory()->create(['worker_contact_id' => $tenant->id, 'credit_contact_id' => $tenant->id, 'work_date' => CarbonImmutable::parse('2026-07-02')->addDays($n)->toDateString(), 'hours' => $part]);
        }
    }
    odpAs('finance-team');

    // 4 h and 24 h of their own, and 6 h over from lot 4 to lot 3: 34 h at $25. The organisation pays 48 h.
    $this->get('/work-hours/periods/2026-07-01')->assertOk()->assertSeeInOrder(['To invoice', '$1,200.00', 'Pass on to Made-up Group', '$850.00', 'Lot 3', 'and 6 h over from other households, so 10 of 24 h count as worked', 'Pass on $250.00 to Made-up Group', 'Lot 4', 'Pass on $600.00 to Made-up Group']);
});

it('bills an organisation by the arrangement recorded on its page (#451)', function (?string $arrangement, string $toInvoice, string $note) {
    WorkHoursRulesFixture::save(['wh.billing_on' => 'yes', 'wh.org_billing' => 'all_hours', 'wh.hours_per_period' => '24', 'wh.rate_per_hour' => '25', 'wh.org_rate' => '']);
    $org = odpOrg();
    $lot = Lot::factory()->create(['lot_no' => '20']);
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $org->id, 'owned_from' => '2010-01-01', 'receives_invoice' => true]);
    $tenant = Contact::factory()->create();
    Occupancy::factory()->create(['contact_id' => $tenant->id, 'household_id' => Household::factory()->create(['lot_id' => $lot->id])->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);
    Entry::factory()->create(['worker_contact_id' => $tenant->id, 'credit_contact_id' => $tenant->id, 'work_date' => '2026-07-02', 'hours' => 14]);
    odpAs('finance-team');
    if ($arrangement !== null) {
        $this->post(route('wh.org-deals.store', [], false), ['contact_id' => $org->id, 'from_date' => '2026-07-01', 'arrangement' => $arrangement, 'decision_ref' => 'Made-up decision'])->assertSessionHasNoErrors();
    }

    $this->get('/work-hours/periods/2026-07-01')->assertOk()->assertSeeTextInOrder(['To invoice', $toInvoice, 'Lot 20', $note]);
})->with([
    'nothing recorded' => [null, '$250.00', 'The organisation has no work hours deal, so it pays for hours not worked'],
    'the deal' => ['deal', '$600.00', 'The organisation pays for all hours owed'],
    'exempt' => ['exempt', '$0.00', 'The organisation is exempt from paying for work hours'],
]);

it('refuses an arrangement it does not know (#451)', function () {
    odpAs('finance-team');
    $this->post(route('wh.org-deals.store', [], false), ['contact_id' => odpOrg()->id, 'from_date' => '2027-07-01', 'arrangement' => 'half', 'decision_ref' => 'CC 1'])->assertSessionHasErrors('arrangement');
});
