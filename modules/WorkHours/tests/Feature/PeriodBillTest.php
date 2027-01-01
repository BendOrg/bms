<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Exemption;
use Modules\WorkHours\Models\OrgDeal;
use Modules\WorkHours\Models\PaperSheet;
use Modules\WorkHours\Models\PeriodBill;
use Modules\WorkHours\Models\PeriodBillLine;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\Obligations\BilledPeriods;
use Modules\WorkHours\Obligations\PeriodCalendar;
use Modules\WorkHours\Tasks\TaskStatus;
use Tests\Support\GroupsFixture;
use Tests\Support\RecordForm;
use Tests\Support\WorkHoursRulesFixture;

beforeEach(function () {
    Mail::fake();
    WorkHoursRulesFixture::save(['wh.billing_on' => 'yes']);
    // The previous period (Jul 2026 – Dec 2026) is still open for recording: the cut-off is 30 days.
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));
});

/** A tenant alone on lot 3, short of hours; the owner pays. Returns the tenant. */
function pbRegister(): Contact
{
    $lot = Lot::factory()->create(['lot_no' => '3']);
    $household = Household::factory()->create(['lot_id' => $lot->id]);
    $tenant = Contact::factory()->inGroup('residents')->create(['first_name' => 'Tess', 'last_name' => 'Tenant']);
    $owner = Contact::factory()->create(['first_name' => 'Olive', 'last_name' => 'Owner']);
    Occupancy::factory()->create(['contact_id' => $tenant->id, 'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $owner->id, 'owned_from' => '2010-01-01', 'receives_invoice' => true]);

    return $tenant;
}

function pbTreasurer(): Contact
{
    return Contact::factory()->inGroup('finance-team')->create();
}

function pbBill(?Contact $by = null): PeriodBill
{
    test()->actingAs($by ?? pbTreasurer())->post('/work-hours/periods/2026-07-01/bill')->assertRedirect('/work-hours/periods/2026-07-01/shortfall');

    return PeriodBill::query()->current()->sole();
}

it('marks an ended period billed, storing the shortfall lines and totals, audited', function () {
    pbRegister();
    $treasurer = pbTreasurer();

    $bill = pbBill($treasurer);

    expect($bill->period_start->toDateString())->toBe('2026-07-01')
        ->and($bill->period_end->toDateString())->toBe('2026-12-31')
        ->and($bill->billed_by)->toBe($treasurer->id)
        ->and($bill->hours)->toBe(20.0)
        ->and($bill->amount)->toBe(500.0);
    $line = PeriodBillLine::query()->sole();
    expect($line->period_bill_id)->toBe($bill->id)
        ->and($line->payer)->toBe('Olive Owner')
        ->and($line->lot_no)->toBe('3')
        ->and($line->hours)->toBe(20.0)
        ->and($line->amount)->toBe(500.0);
    expect(AuditEntry::query()->where('subject_type', PeriodBill::class)->where('action', 'create')->exists())->toBeTrue()
        ->and(AuditEntry::query()->where('subject_type', PeriodBillLine::class)->where('action', 'create')->exists())->toBeTrue();

    $this->actingAs($treasurer)->get('/work-hours/periods/2026-07-01/shortfall')->assertOk()->assertSee('Billed on 20 January 2027');
});

// #217: the shortfall page wrote no status block, so this message was lost.
it('tells the treasurer on the shortfall page that the period is marked billed', function () {
    pbRegister();

    $this->actingAs(pbTreasurer())->followingRedirects()->post('/work-hours/periods/2026-07-01/bill')
        ->assertOk()->assertSee('The period is marked billed.');
});

it('refuses to bill a period twice, a period not ended yet, and anyone without the ability', function () {
    pbRegister();
    pbBill();

    $this->actingAs(pbTreasurer())->post('/work-hours/periods/2026-07-01/bill')->assertSessionHasErrors('bill');
    $this->actingAs(pbTreasurer())->post('/work-hours/periods/2027-01-01/bill')->assertSessionHasErrors('bill');
    foreach (['residents', 'auditors', 'convenors'] as $group) {
        $this->actingAs(Contact::factory()->inGroup($group)->create())->post('/work-hours/periods/2026-07-01/bill')->assertForbidden();
    }

    expect(PeriodBill::query()->count())->toBe(1);
});

it('refuses new hours, a withdrawal and a carry into a billed period', function () {
    $tenant = pbRegister();
    $task = Task::factory()->approved()->create();
    GroupsFixture::member($task->project->group, $tenant, '2020-01-01');
    $entry = Entry::factory()->create(['worker_contact_id' => $tenant->id, 'credit_contact_id' => $tenant->id, 'task_id' => $task->id, 'work_date' => '2026-12-10', 'hours' => 2]);
    pbBill();
    $treasurer = pbTreasurer();

    $this->actingAs($tenant)->post('/work-hours/record', RecordForm::line(['task_id' => $task->id, 'work_date' => '2026-12-15', 'hours' => '2']))->assertSessionHasErrors('lines.0.work_date');
    // An officer may withdraw a paper line, whoever did the work (#452).
    $entry->forceFill(['paper_sheet_id' => PaperSheet::factory()->create()->id])->save();
    $this->actingAs($treasurer)->post("/work-hours/entries/{$entry->id}/withdraw", ['reason' => 'Made-up'])->assertSessionHasErrors('entry');
    expect($entry->fresh()->withdrawn_at)->toBeNull();

    // Hours in the open period still go in.
    $this->actingAs($tenant)->post('/work-hours/record', RecordForm::line(['task_id' => $task->id, 'work_date' => '2027-01-15', 'hours' => '2']))->assertSessionHasNoErrors();

    // Carried into the billed period: refused.
    WorkHoursRulesFixture::save(['wh.billing_on' => 'yes', 'wh.carry_over' => 'everyone'], '2027-01-01');
    $this->actingAs($tenant)->post('/work-hours/record', RecordForm::line(['task_id' => $task->id, 'work_date' => '2027-01-16', 'hours' => '1', 'count_in_period' => '2026-07-01']))->assertSessionHasErrors('lines.0.count_in_period');
    expect(Entry::query()->count())->toBe(2);
});

it('refuses an exemption added or withdrawn over a billed period', function () {
    $tenant = pbRegister();
    $old = Exemption::factory()->create(['contact_id' => $tenant->id, 'from_date' => '2026-12-01', 'to_date' => '2026-12-05', 'share' => 1, 'decision_ref' => 'Made-up']);
    pbBill();
    $treasurer = pbTreasurer();

    $this->actingAs($treasurer)->post('/work-hours/exemptions', ['contact_id' => $tenant->id, 'from' => '2026-11-01', 'to' => '', 'share' => '0.5', 'decision_ref' => 'Made-up'])->assertSessionHasErrors('from');
    $this->actingAs($treasurer)->post("/work-hours/exemptions/{$old->id}/withdraw", ['reason' => 'Made-up'])->assertSessionHasErrors('exemption');
    expect($old->fresh()->withdrawn_at)->toBeNull();

    $this->actingAs($treasurer)->post('/work-hours/exemptions', ['contact_id' => $tenant->id, 'from' => '2027-01-01', 'to' => '', 'share' => '0.5', 'decision_ref' => 'Made-up'])->assertSessionHasNoErrors();
});

it('refuses to decline a task with hours in a billed period, even for someone who reviews tasks', function () {
    $tenant = pbRegister();
    $task = Task::factory()->approved()->create();
    Entry::factory()->create(['worker_contact_id' => $tenant->id, 'credit_contact_id' => $tenant->id, 'task_id' => $task->id, 'work_date' => '2026-12-10', 'hours' => 2]);
    pbBill();

    $this->actingAs(pbTreasurer())->post("/work-hours/tasks/{$task->id}/decline", ['note' => 'Made-up'])->assertSessionHasErrors('task');
    expect($task->fresh()->status)->toBe(TaskStatus::Listed);
});

it('withdraws the billing mark with a reason, and the period takes changes again', function () {
    $tenant = pbRegister();
    $task = Task::factory()->approved()->create();
    GroupsFixture::member($task->project->group, $tenant, '2020-01-01');
    $bill = pbBill();
    $treasurer = pbTreasurer();

    $this->actingAs($treasurer)->post("/work-hours/period-bills/{$bill->id}/withdraw", ['reason' => ''])->assertSessionHasErrors('reason');
    $this->actingAs(Contact::factory()->inGroup('auditors')->create())->post("/work-hours/period-bills/{$bill->id}/withdraw", ['reason' => 'Made-up'])->assertForbidden();
    $this->actingAs($treasurer)->post("/work-hours/period-bills/{$bill->id}/withdraw", ['reason' => 'Made-up: invoices voided'])->assertRedirect('/work-hours/periods/2026-07-01/shortfall');

    expect($bill->fresh()->withdrawn_at)->not->toBeNull();
    $this->actingAs($tenant)->post('/work-hours/record', RecordForm::line(['task_id' => $task->id, 'work_date' => '2026-12-15', 'hours' => '2']))->assertSessionHasNoErrors();
});

it('shows what was billed beside the live figures when they no longer agree', function () {
    pbRegister();
    pbBill();
    // A back-dated register change after billing: a second tenant on a new lot.
    $lot = Lot::factory()->create(['lot_no' => '4']);
    $household = Household::factory()->create(['lot_id' => $lot->id]);
    $late = Contact::factory()->create(['first_name' => 'Lara', 'last_name' => 'Late']);
    $owner = Contact::factory()->create(['first_name' => 'Ozzie', 'last_name' => 'Owner']);
    Occupancy::factory()->create(['contact_id' => $late->id, 'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $owner->id, 'owned_from' => '2010-01-01', 'receives_invoice' => true]);

    $this->actingAs(pbTreasurer())->get('/work-hours/periods/2026-07-01/shortfall')->assertOk()
        ->assertSee('The figures have changed since the period was billed')
        ->assertSee('$500.00')
        ->assertSee('$1,000.00');
});

it('stamps the recipient on each billed line, and keeps it when the invoice tick moves on (#191)', function () {
    pbRegister();
    $olive = Contact::query()->where('first_name', 'Olive')->sole();
    $bill = pbBill();
    $line = PeriodBillLine::query()->sole();
    expect($line->payer_contact_id)->toBe($olive->id)->and($line->payer)->toBe('Olive Owner');

    // A co-owner with the same name takes the invoices after billing.
    $other = Contact::factory()->create(['first_name' => 'Olive', 'last_name' => 'Owner']);
    $coOwner = LotOwner::factory()->create(['lot_id' => Lot::query()->where('lot_no', '3')->value('id'), 'contact_id' => $other->id, 'owned_from' => '2015-01-01']);
    LotOwner::moveInvoiceTickTo($coOwner);

    expect($line->fresh()->payer_contact_id)->toBe($olive->id)
        ->and($bill->fresh()->lines->pluck('payer_contact_id')->all())->toBe([$olive->id]);
    // The live list now bills the co-owner: the page says the bill differs, though the names agree.
    $this->actingAs(pbTreasurer())->get('/work-hours/periods/2026-07-01/shortfall')->assertOk()
        ->assertSee('The figures have changed since the period was billed');
});

it('refuses to change the recipient stamped on a billed line (#191)', function () {
    pbRegister();
    pbBill();
    $line = PeriodBillLine::query()->sole();

    $line->payer_contact_id = Contact::factory()->create()->id;
    expect(fn () => $line->save())->toThrow(LogicException::class);
});

it('keeps one current mark per period in the database, and lets a withdrawn period be marked again (#330)', function () {
    pbRegister();
    $first = pbBill();

    $second = new PeriodBill;
    $second->period_start = '2026-07-01';
    $second->period_end = '2026-12-31';
    $second->hours = 0;
    $second->amount = 0;
    $second->billed_by = $first->billed_by;
    expect(fn () => DB::transaction(fn () => $second->save()))->toThrow(UniqueConstraintViolationException::class);

    $first->withdraw('Invoices entered again');
    $again = pbBill();

    expect($again->id)->not->toBe($first->id)
        ->and(PeriodBill::query()->where('period_start', '2026-07-01')->count())->toBe(2);
});

it('answers a second mark that slips past the check with a clear message, not an error page (#330)', function () {
    pbRegister();
    $treasurer = pbTreasurer();
    // Another click marks the period between this one's check and its insert.
    $raced = false;
    PeriodBill::creating(function (PeriodBill $bill) use (&$raced) {
        if (! $raced) {
            $raced = true;
            $other = new PeriodBill;
            $other->period_start = $bill->period_start;
            $other->period_end = $bill->period_end;
            $other->hours = 0;
            $other->amount = 0;
            $other->billed_by = $bill->billed_by;
            $other->save();
        }
    });

    $this->actingAs($treasurer)->post('/work-hours/periods/2026-07-01/bill')
        ->assertSessionHasErrors(['bill' => 'This period is already marked billed.']);
    // The raced mark is undone with this one here, as both run in the test's transaction; on the
    // site it is the other click's own, committed mark.
    expect(PeriodBillLine::query()->count())->toBe(0);
});

it('does not flag a billed period as changed when only the payer\'s name changed (#331)', function () {
    pbRegister();
    pbBill();
    $olive = Contact::query()->where('first_name', 'Olive')->sole();
    $olive->last_name = 'Newname';
    $olive->save();

    $this->actingAs(pbTreasurer())->get('/work-hours/periods/2026-07-01/shortfall')->assertOk()
        ->assertSee('Olive Newname')
        ->assertDontSee('The figures have changed since the period was billed');
});

it('shows the changed-since-billing notice on the overview, the GM summary and My hours of the lots that changed (#202)', function () {
    $tess = pbRegister();
    pbBill();
    $notice = 'The figures have changed since the period was billed';
    $treasurer = pbTreasurer();
    $this->actingAs($treasurer)->get('/work-hours/periods/2026-07-01')->assertOk()->assertDontSee($notice);
    $this->actingAs($treasurer)->get('/work-hours/periods/2026-07-01/summary')->assertOk()->assertDontSee($notice);

    // A back-dated register change after billing: a second tenant on a new lot.
    $lot = Lot::factory()->create(['lot_no' => '4']);
    $household = Household::factory()->create(['lot_id' => $lot->id]);
    $late = Contact::factory()->inGroup('residents')->create(['first_name' => 'Lara', 'last_name' => 'Late']);
    $owner = Contact::factory()->create(['first_name' => 'Ozzie', 'last_name' => 'Owner']);
    Occupancy::factory()->create(['contact_id' => $late->id, 'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $owner->id, 'owned_from' => '2010-01-01', 'receives_invoice' => true]);

    $this->actingAs($treasurer)->get('/work-hours/periods/2026-07-01')->assertOk()->assertSee($notice)->assertSee('$1,000.00');
    $this->actingAs($treasurer)->get('/work-hours/periods/2026-07-01/summary')->assertOk()->assertSee($notice);
    $this->actingAs($late)->get('/work-hours?period=2026-07-01')->assertOk()
        ->assertSee('its figures here have changed since, so they may differ from the invoice');
    // Lot 3's lines are as billed.
    $this->actingAs($tess)->get('/work-hours?period=2026-07-01')->assertOk()
        ->assertDontSee('its figures here have changed since');
});

it('works out the lines only once the period is locked and found unbilled (#202)', function () {
    pbRegister();
    $treasurer = pbTreasurer();
    pbBill($treasurer);
    $period = app(PeriodCalendar::class)->fromKey('2026-07-01');
    $workedOut = false;

    expect(fn () => app(BilledPeriods::class)->mark($treasurer, $period, function () use (&$workedOut): array {
        $workedOut = true;

        return [];
    }, true))->toThrow(ValidationException::class, 'This period is already marked billed.');
    expect($workedOut)->toBeFalse();
});

/** Lot 12, owned by an organisation, with two households; a tenant lives in one all period, nobody in the other. */
function pbOrganisationLot(): void
{
    WorkHoursRulesFixture::save(['wh.billing_on' => 'yes', 'wh.org_billing' => 'all_hours']);
    $lot = Lot::factory()->create(['lot_no' => '12']);
    $lived = Household::factory()->create(['lot_id' => $lot->id]);
    Household::factory()->create(['lot_id' => $lot->id]);
    $tenant = Contact::factory()->create(['first_name' => 'Tom', 'last_name' => 'Tenant']);
    Occupancy::factory()->create(['contact_id' => $tenant->id, 'household_id' => $lived->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);
    $org = Contact::factory()->organisation('Made-up Housing Co-op')->create();
    OrgDeal::factory()->create(['contact_id' => $org->id, 'from_date' => '2010-01-01']);
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $org->id, 'owned_from' => '2010-01-01', 'receives_invoice' => true]);
}

it('bills an organisation all hours for the households lived in, by the days (#202)', function () {
    pbOrganisationLot();

    pbBill();

    $line = PeriodBillLine::query()->sole();
    expect([$line->lot_no, $line->hours, $line->amount])->toBe(['12', 20.0, 500.0])
        ->and($line->description)->toBe('all hours owed for 1 household, lived in for all 184 days of the period, Jul 2026 – Dec 2026');
});

it('leaves a bill made before households were counted by days as it was billed (#202)', function () {
    pbOrganisationLot();
    $treasurer = pbTreasurer();
    // Billed when every current household counted: 2 × 20 h at $25.
    $bill = new PeriodBill;
    $bill->period_start = '2026-07-01';
    $bill->period_end = '2026-12-31';
    $bill->hours = 40;
    $bill->amount = 1000;
    $bill->billed_by = $treasurer->id;
    $bill->save();
    $old = new PeriodBillLine;
    $old->period_bill_id = $bill->id;
    $old->line_no = 1;
    $old->payer = 'Made-up Housing Co-op';
    $old->lot_no = '12';
    $old->hours = 40;
    $old->amount = 1000;
    $old->description = 'all hours owed by 2 households, Jul 2026 – Dec 2026';
    $old->currency = 'Dollars';
    $old->save();

    $this->actingAs($treasurer)->get('/work-hours/periods/2026-07-01/shortfall')->assertOk()
        ->assertSee('The figures have changed since the period was billed')
        ->assertSee('$1,000.00')
        ->assertSee('$500.00');

    $kept = PeriodBillLine::query()->sole();
    expect([$kept->hours, $kept->amount, $kept->description])->toBe([40.0, 1000.0, 'all hours owed by 2 households, Jul 2026 – Dec 2026'])
        ->and([$bill->fresh()->hours, $bill->fresh()->amount])->toBe([40.0, 1000.0]);
});

it('keeps the withdraw the billing mark form behind a button and opens it again when refused', function () {
    pbRegister();
    $bill = pbBill();
    $page = '/work-hours/periods/2026-07-01/shortfall';

    $html = $this->actingAs(pbTreasurer())->get($page)->assertOk()->getContent();
    expect($html)->toContain('data-dialog-open="withdraw-billing-mark"')
        ->and(Str::before($html, '<dialog id="withdraw-billing-mark"'))->not->toContain('name="reason"');
    $this->followingRedirects()->from($page)->post("/work-hours/period-bills/{$bill->id}/withdraw", ['reason' => '', 'dialog' => 'withdraw-billing-mark'])
        ->assertOk()->assertSee('<dialog id="withdraw-billing-mark" data-open-on-load', false);
});

it('bills each lot of an organisation with the deal its share of the pooled shortfall (#411)', function () {
    // Lots 3, 4 and 6 of one organisation, a tenant on each owing 20 h; they do 25, 15 and 18. On their own
    // lots 4 and 6 are 5 and 2 h short; pooled, 60 owed and 58 done: 2 h, 2 × 5/7 and 2 × 2/7 at $25.
    WorkHoursRulesFixture::save(['wh.billing_on' => 'yes', 'wh.org_billing' => 'shortfall']);
    $org = Contact::factory()->organisation('Made-up Housing Co-op')->create();
    $task = Task::factory()->approved()->create();
    foreach (['3' => [10, 10, 5], '4' => [10, 5], '6' => [10, 8]] as $lotNo => $entries) {
        $lot = Lot::factory()->create(['lot_no' => (string) $lotNo]);
        LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $org->id, 'owned_from' => '2010-01-01', 'receives_invoice' => true]);
        $tenant = Contact::factory()->create(['first_name' => 'Tenant', 'last_name' => "Lot{$lotNo}"]);
        Occupancy::factory()->create(['contact_id' => $tenant->id, 'household_id' => Household::factory()->create(['lot_id' => $lot->id])->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);
        foreach ($entries as $day => $hours) {
            Entry::factory()->create(['worker_contact_id' => $tenant->id, 'credit_contact_id' => $tenant->id, 'task_id' => $task->id, 'work_date' => '2026-11-0'.($day + 1), 'hours' => $hours]);
        }
    }
    OrgDeal::factory()->create(['contact_id' => $org->id, 'from_date' => '2026-07-01', 'pools' => true]);

    $bill = pbBill();

    $lines = PeriodBillLine::query()->orderBy('lot_no')->get();
    expect($lines->map(fn (PeriodBillLine $l): array => [$l->lot_no, $l->hours, $l->amount])->all())->toBe([['4', 1.43, 35.75], ['6', 0.57, 14.25]])
        ->and($lines[0]->description)->toBe('work hours short, Jul 2026 – Dec 2026, pooled with lots 3, 4 and 6 under the organisation\'s deal')
        ->and($lines[0]->payer_contact_id)->toBe($org->id)
        ->and([$bill->hours, $bill->amount])->toBe([2.0, 50.0]);
});
