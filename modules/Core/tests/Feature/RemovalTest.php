<?php

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Core\Access\LoginKind;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Audit\ChainCheck;
use Modules\Core\Models\AccessGroupMember;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\AuditPersonal;
use Modules\Core\Models\Contact;
use Modules\Core\Models\IpBlock;
use Modules\Core\Models\RemovalRequest;
use Modules\Core\Privacy\Removals;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Models\PaperSheet;
use Tests\Support\PolicyFixture;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '3', 'core.groups_not_leaving' => '', 'core.roll_keep_years' => '7'], '2016-07-01');
});

function rmOfficer(): Contact
{
    return Contact::factory()->inGroup('admin-team')->create();
}

function rmPrepared(Contact $person): RemovalRequest
{
    $removals = app(Removals::class);
    $preparer = rmOfficer();
    $request = $removals->ask($person, $person, 'on_page');
    $removals->prepare($request, $preparer);

    return $request;
}

function rmConfirm(RemovalRequest $request, ?Contact $by = null): Contact
{
    $by ??= rmOfficer();
    test()->actingAs($by);
    app(Removals::class)->confirm($request, $by);

    return $by;
}

function rmPerson(string $email = 'zq@example.test'): Contact
{
    return Contact::factory()->create([
        'first_name' => 'Zebedee', 'last_name' => 'Quux', 'email' => $email,
        'birth_date' => '1980-02-03', 'phone' => '02 5550 1234', 'mobile' => '0400 000 111',
        'address' => '1 Made-up Road', 'notes' => 'Prefers mornings',
    ]);
}

it('refuses confirmation by the person who prepared it, even a system admin', function () {
    $admin = Contact::factory()->systemAdmin()->create();
    Contact::factory()->systemAdmin()->create();
    $person = rmPerson();
    $removals = app(Removals::class);
    $request = $removals->ask($person, $admin, 'email');
    $removals->prepare($request, $admin);

    $this->actingAs($admin);
    expect(fn () => $removals->confirm($request, $admin))->toThrow(AuthorizationException::class);

    expect($request->fresh()->status)->toBe('prepared')
        ->and($person->fresh()->phone)->toBe('02 5550 1234')
        ->and($person->fresh()->login)->toBe(LoginKind::User);
});

it('confirms only once when two people confirm at the same time', function () {
    $person = rmPerson();
    $request = rmPrepared($person);
    $stale = RemovalRequest::query()->findOrFail($request->id);

    rmConfirm($request);
    rmConfirm($stale);

    expect(AuditEntry::query()->where('action', 'confirm')->count())->toBe(1)
        ->and(AuditEntry::query()->where('action', 'removed')->count())->toBe(1)
        ->and(AuditEntry::query()->where('action', 'login_change')->where('subject_id', $person->id)->count())->toBe(1)
        ->and($request->fresh()->status)->toBe('done');
});

it('refuses to confirm while a blocker remains', function () {
    $person = rmPerson();
    Occupancy::factory()->create(['contact_id' => $person->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);
    $request = rmPrepared($person);

    expect(fn () => rmConfirm($request))->toThrow(ValidationException::class);

    expect($request->fresh()->status)->toBe('prepared')
        ->and($person->fresh()->phone)->toBe('02 5550 1234')
        ->and(AuditEntry::query()->where('action', 'confirm')->count())->toBe(0);
});

it('removes an associate at once', function () {
    $person = rmPerson();
    // He acted for others and is named in entries: all of that text goes.
    $this->actingAs($person);
    AuditTrail::record('core', 'test', "{$person->auditRef()} did something.");
    $request = rmPrepared($person);
    rmConfirm($request);

    $person->refresh();
    expect($person->isRemoved())->toBeTrue()
        ->and($person->name)->toBe("Removed person {$person->id}")
        ->and($person->list_name)->toBe("Removed person {$person->id}")
        ->and($person->removal_request_id)->toBe($request->id)
        ->and($person->login)->toBe(LoginKind::None)
        ->and(AccessGroupMember::query()->current()->where('contact_id', $person->id)->count())->toBe(0);
    foreach (['first_name', 'last_name', 'organisation_name', 'email', 'login_email', 'address', 'phone', 'mobile', 'birth_date', 'notes', 'password', 'remember_token'] as $column) {
        expect($person->getRawOriginal($column))->toBeNull();
    }

    expect(AuditPersonal::query()->where('contact_id', $person->id)->count())->toBeGreaterThan(0)
        ->and(AuditPersonal::query()->where('contact_id', $person->id)->whereNotNull('value')->count())->toBe(0)
        ->and(DB::table('audit_personal')->where('value', 'like', '%Zebedee%')->orWhere('value', 'like', '%zq@%')->count())->toBe(0)
        ->and(DB::table('audit_entries')->where('summary', 'like', '%Zebedee%')->count())->toBe(0)
        ->and(ChainCheck::run()->intact)->toBeTrue();

    $request->refresh();
    expect($request->status)->toBe('done')
        ->and($request->now_wiped_at)->not->toBeNull()
        ->and($request->rest_wiped_at)->not->toBeNull()
        ->and($request->roll_until)->toBeNull()
        ->and(AuditEntry::query()->where('action', 'removed')->sole()->summary)->toBe("A person's data was removed on request #{$request->id}.");
});

it('keeps roll data of an owner and wipes the rest', function () {
    $person = rmPerson();
    LotOwner::factory()->create(['contact_id' => $person->id, 'owned_from' => '2015-01-01', 'owned_to' => '2020-06-30']);
    $request = rmPrepared($person);
    rmConfirm($request);

    $person->refresh();
    expect($person->phone)->toBeNull()->and($person->mobile)->toBeNull()
        ->and($person->birth_date)->toBeNull()->and($person->notes)->toBeNull()
        ->and($person->login)->toBe(LoginKind::None)
        ->and($person->first_name)->toBe('Zebedee')->and($person->last_name)->toBe('Quux')
        ->and($person->email)->toBe('zq@example.test')->and($person->address)->toBe('1 Made-up Road')
        ->and($person->isRemoved())->toBeFalse();

    $request->refresh();
    expect($request->status)->toBe('waiting')
        ->and($request->now_wiped_at)->not->toBeNull()
        ->and($request->rest_wiped_at)->toBeNull()
        ->and($request->roll_until->toDateString())->toBe('2027-06-30');
});

it('leaves the keeping period open while the person is still on the roll', function () {
    $person = rmPerson();
    $lot = Lot::factory()->create();
    // Another owner receives the invoices, so nothing blocks; he still owns the lot.
    LotOwner::factory()->create(['lot_id' => $lot->id, 'owned_from' => '2015-01-01']);
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $person->id, 'owned_from' => '2015-01-01']);
    LotOwner::factory()->create(['contact_id' => $person->id, 'owned_from' => '2010-01-01', 'owned_to' => '2014-12-31']);
    $request = rmPrepared($person);
    rmConfirm($request);

    expect($request->fresh()->status)->toBe('waiting')->and($request->fresh()->roll_until)->toBeNull();
});

it('waits for bills until Finance Team says they are settled', function () {
    $person = rmPerson();
    Occupancy::factory()->create(['contact_id' => $person->id, 'role' => 'family', 'moved_in' => '2020-01-01', 'moved_out' => '2026-06-01', 'receives_bills' => true]);
    $request = rmPrepared($person);
    rmConfirm($request);

    expect($request->fresh()->status)->toBe('waiting')->and($request->fresh()->roll_until)->toBeNull();

    $this->artisan('core:finish-removals')->assertExitCode(0);
    expect($request->fresh()->status)->toBe('waiting')->and($person->fresh()->first_name)->toBe('Zebedee');

    $resident = Contact::factory()->inGroup('residents')->create();
    expect(fn () => app(Removals::class)->billsSettled($request, $resident, 'MYOB'))->toThrow(AuthorizationException::class);

    $finance = Contact::factory()->inGroup('finance-team')->create();
    $this->actingAs($finance);
    app(Removals::class)->billsSettled($request, $finance, 'Paid, see MYOB 2026-14');
    expect($request->fresh()->bills_settled_by)->toBe($finance->id)
        ->and(AuditEntry::query()->where('action', 'bills_settled')->sole()->summary)->toBe("The bills of the person on removal request #{$request->id} are settled.");

    $this->artisan('core:finish-removals')->assertExitCode(0);
    expect($request->fresh()->status)->toBe('done')->and($person->fresh()->isRemoved())->toBeTrue();
});

it('ends the log-in as BMS', function () {
    $person = rmPerson();
    DB::table('sessions')->insert(['id' => 'made-up-session', 'user_id' => $person->id, 'ip_address' => '10.0.0.1', 'payload' => '', 'last_activity' => time()]);
    DB::table('password_reset_tokens')->insert(['email' => 'zq@example.test', 'token' => 'made-up', 'created_at' => now()]);
    $request = rmPrepared($person);
    rmConfirm($request);

    $entry = AuditEntry::query()->where('action', 'login_change')->where('subject_id', $person->id)->sole();
    expect($entry->user_id)->toBeNull()
        ->and($entry->summary)->toBe("A log-in (User) was ended by BMS for removal request #{$request->id}.")
        ->and(DB::table('sessions')->where('user_id', $person->id)->count())->toBe(0)
        ->and(DB::table('password_reset_tokens')->where('email', 'zq@example.test')->count())->toBe(0)
        ->and(AccessGroupMember::query()->where('contact_id', $person->id)->sole()->withdrawal_reason)->toBe("Removal request #{$request->id}");
});

it('hides a removed person from pickers but not from history', function () {
    $person = rmPerson();
    $household = Household::factory()->create();
    Occupancy::factory()->create(['household_id' => $household->id, 'contact_id' => $person->id, 'role' => 'family', 'moved_in' => '2020-01-01', 'moved_out' => '2026-01-01']);
    $request = rmPrepared($person);
    // A family member who never got bills goes at once.
    rmConfirm($request);
    expect($person->fresh()->isRemoved())->toBeTrue();

    expect(Contact::current()->whereKey($person->id)->exists())->toBeFalse();

    $officer = Contact::factory()->inGroup('admin-team')->create();
    $this->actingAs($officer)->get('/contacts')->assertOk()->assertDontSee("Removed person {$person->id}")->assertDontSee('Zebedee');
    $this->actingAs($officer)->get("/register/lots/{$household->lot_id}")->assertOk()->assertSee("Removed person {$person->id}")->assertDontSee('Zebedee');
});

it('refuses a second open request', function () {
    $person = rmPerson();
    app(Removals::class)->ask($person, $person, 'on_page');

    expect(fn () => app(Removals::class)->ask($person, rmOfficer(), 'email'))->toThrow(ValidationException::class);
});

it('withdraws a request before confirmation only', function () {
    $person = rmPerson();
    $officer = rmOfficer();
    $this->actingAs($officer);
    $request = app(Removals::class)->ask($person, $person, 'on_page');
    app(Removals::class)->withdraw($request, $officer, 'Asked by mistake');

    expect($request->fresh()->status)->toBe('withdrawn')->and($request->fresh()->withdrawn_at)->not->toBeNull();

    $done = rmPrepared(rmPerson('other@example.test'));
    rmConfirm($done);
    expect(fn () => app(Removals::class)->withdraw($done, $officer, 'Too late'))->toThrow(ValidationException::class);
});

it('shows no "now" name for a removed actor on the audit trail', function () {
    $person = rmPerson();
    $this->actingAs($person);
    AuditTrail::record('core', 'test', 'Something happened.');
    rmConfirm(rmPrepared($person));

    $finance = Contact::factory()->inGroup('finance-team')->create();
    $this->actingAs($finance)->get('/audit')->assertOk()->assertSee("Removed person {$person->id}")->assertDontSee('Zebedee')->assertDontSee('(now');
});

it('undoes the whole confirmation when a file will not delete', function () {
    Storage::fake('local');
    $person = rmPerson();
    Storage::disk('local')->put('paper/stuck.pdf', 'x');
    $sheet = PaperSheet::factory()->create(['contact_id' => $person->id, 'scan_path' => 'paper/stuck.pdf']);
    $request = rmPrepared($person);
    Storage::shouldReceive('disk')->with('local')->andReturn(new class
    {
        public function exists(string $p): bool
        {
            return true;
        }

        public function delete(string $p): bool
        {
            return false;
        }
    });

    expect(fn () => rmConfirm($request))->toThrow(RuntimeException::class);

    expect($request->fresh()->status)->toBe('prepared')
        ->and($request->fresh()->confirmed_by)->toBeNull()
        ->and($person->fresh()->phone)->toBe('02 5550 1234')
        ->and($person->fresh()->login)->toBe(LoginKind::User)
        ->and($sheet->fresh()->scan_path)->toBe('paper/stuck.pdf')
        ->and(AuditEntry::query()->where('action', 'confirm')->count())->toBe(0);
});

it('lifts blocks on the addresses the person used and clears the address', function () {
    $person = rmPerson();
    DB::table('sessions')->insert(['id' => 'made-up-session', 'user_id' => $person->id, 'ip_address' => '10.0.0.1', 'payload' => '', 'last_activity' => time()]);
    // An address from an audit entry he wrote, not from a session.
    $this->actingAs($person);
    request()->server->set('REMOTE_ADDR', '10.0.0.2');
    AuditTrail::record('core', 'test', 'He did something.');
    request()->server->set('REMOTE_ADDR', '127.0.0.1');
    $fromSession = IpBlock::create(['ip_address' => '10.0.0.1', 'failures' => 10, 'blocked_until' => now()->addHour()]);
    $fromTrail = IpBlock::create(['ip_address' => '10.0.0.2', 'failures' => 10, 'blocked_until' => now()->addHour()]);
    $lifted = IpBlock::create(['ip_address' => '10.0.0.1', 'failures' => 10, 'blocked_until' => now()->addHour()]);
    $lifted->withdraw('Lifted by hand');
    $other = IpBlock::create(['ip_address' => '10.9.9.9', 'failures' => 10, 'blocked_until' => now()->addHour()]);
    $request = rmPrepared($person);
    rmConfirm($request);

    expect($fromSession->fresh()->withdrawal_reason)->toBe("Removal request #{$request->id}")
        ->and($fromTrail->fresh()->withdrawal_reason)->toBe("Removal request #{$request->id}")
        ->and($lifted->fresh()->withdrawal_reason)->toBe('Lifted by hand')
        ->and($other->fresh()->withdrawn_at)->toBeNull()
        ->and($other->fresh()->ip_address)->toBe('10.9.9.9')
        ->and(AuditEntry::query()->where('subject_type', $fromSession->getMorphClass())->where('action', 'withdraw')->count())->toBe(3);
    foreach ([$fromSession, $fromTrail, $lifted] as $block) {
        expect($block->fresh()->ip_address)->toBeNull();
    }

    $blockEntries = AuditEntry::query()->where('subject_type', $fromSession->getMorphClass())->pluck('id');
    expect(AuditEntry::query()->where('subject_type', $fromSession->getMorphClass())->where('summary', "IP block #{$lifted->id}: its address was removed for removal request #{$request->id}.")->count())->toBe(1)
        ->and(AuditPersonal::query()->whereIn('audit_entry_id', $blockEntries)->whereIn('value', ['10.0.0.1', '10.0.0.2'])->count())->toBe(0)
        ->and(AuditPersonal::query()->whereIn('audit_entry_id', $blockEntries)->where('value', '10.9.9.9')->count())->toBe(1)
        ->and(DB::table('audit_personal')->whereIn('value', ['10.0.0.1', '10.0.0.2'])->count())->toBe(0)
        ->and(ChainCheck::run()->intact)->toBeTrue();

    $finance = Contact::factory()->inGroup('finance-team')->create();
    $this->actingAs($finance)->get('/ip-blocks')->assertOk()->assertSee('removed')->assertDontSee('10.0.0.1');
});

it('withdraws the care of the person, so no carer acts for them', function () {
    $carer = Contact::factory()->create();
    $person = rmPerson();
    $link = CarerLink::factory()->create(['contact_id' => $person->id, 'carer_contact_id' => $carer->id, 'from' => '2020-01-01']);
    $ended = CarerLink::factory()->create(['contact_id' => $person->id, 'carer_contact_id' => Contact::factory()->create()->id, 'from' => '2018-01-01', 'to' => '2019-01-01']);
    $request = rmPrepared($person);
    rmConfirm($request);

    $entry = AuditEntry::query()->where('subject_type', $link->getMorphClass())->where('subject_id', $link->id)->where('action', 'withdraw')->sole();
    expect($link->fresh()->withdrawn_at)->not->toBeNull()
        ->and($entry->summary)->toBe("CarerLink #{$link->id} withdrawn: Removal request #{$request->id}")
        ->and($entry->user_id)->toBeNull()
        ->and($ended->fresh()->withdrawn_at)->toBeNull()
        ->and($carer->fresh()->isCarerOf($person->fresh()))->toBeFalse();
});

it('refuses a removed person in the forms that pick someone', function () {
    $person = rmPerson();
    rmConfirm(rmPrepared($person));
    expect($person->fresh()->isRemoved())->toBeTrue();
    $finance = Contact::factory()->inGroup('finance-team')->create();
    $this->actingAs($finance);

    $this->post('/work-hours/exemptions', ['contact_id' => $person->id, 'from' => '2027-01-01', 'to' => '', 'share' => '0.5', 'decision_ref' => 'CC 3 Mar 2027'])
        ->assertSessionHasErrors('contact_id');
    $this->post('/work-hours/paper', ['contact_id' => $person->id, 'received_date' => '2027-01-19', 'hours_on_sheet' => '2'])
        ->assertSessionHasErrors('contact_id');
    $household = Household::factory()->create();
    $this->post("/register/households/{$household->id}/move-in", ['contact_id' => $person->id, 'role' => 'family', 'moved_in' => '2027-01-01'])
        ->assertSessionHasErrors('contact_id');
    $lot = Lot::factory()->create();
    $this->post("/register/lots/{$lot->id}/owners", ['owner_kind' => 'existing', 'contact_id' => $person->id, 'owned_from' => '2027-01-01'])
        ->assertSessionHasErrors('contact_id');
    $cared = Contact::factory()->create();
    $this->post("/contacts/{$cared->id}/carers", ['carer_contact_id' => $person->id, 'from' => '2027-01-01'])
        ->assertSessionHasErrors('carer_contact_id');
});

it('clears the addresses of failed log-ins and password requests for the person, which have no actor', function () {
    $person = rmPerson();
    // A guest typed his email from an address of their own: the email slot is his, the IP slot nobody's.
    auth()->logout();
    request()->server->set('REMOTE_ADDR', '10.0.0.5');
    AuditTrail::record('core', 'login_failed', 'Failed log-in for {email}.', personal: AuditTrail::emailSlot($person->email));
    request()->server->set('REMOTE_ADDR', '10.0.0.6');
    AuditTrail::record('core', 'login_failed', 'Failed log-in for {email}.', personal: AuditTrail::emailSlot('someone-else@example.test'));
    request()->server->set('REMOTE_ADDR', '127.0.0.1');
    $block = IpBlock::create(['ip_address' => '10.0.0.5', 'failures' => 10, 'blocked_until' => now()->addHour()]);
    $request = rmPrepared($person);
    rmConfirm($request);

    expect(DB::table('audit_personal')->where('value', '10.0.0.5')->count())->toBe(0)
        ->and(DB::table('audit_personal')->where('slot', 'ip')->whereNull('contact_id')->whereNull('value')->whereNotNull('digest')->count())->toBeGreaterThanOrEqual(1)
        ->and(DB::table('audit_personal')->where('value', '10.0.0.6')->count())->toBe(1)
        ->and($block->fresh()->withdrawal_reason)->toBe("Removal request #{$request->id}")
        ->and($block->fresh()->ip_address)->toBeNull()
        ->and(ChainCheck::run()->intact)->toBeTrue();
});

it('wipes the phones and addresses of a waiting owner from the trail at once, and keeps the name', function () {
    $person = rmPerson();
    LotOwner::factory()->create(['contact_id' => $person->id, 'owned_from' => '2015-01-01', 'owned_to' => '2020-06-30']);
    $this->actingAs($person);
    request()->server->set('REMOTE_ADDR', '10.0.0.7');
    AuditTrail::record('core', 'test', "{$person->auditRef()} did something.");
    request()->server->set('REMOTE_ADDR', '127.0.0.1');
    $person->phone = '02 5550 4321';
    $person->save();
    $request = rmPrepared($person);
    rmConfirm($request);

    expect($request->fresh()->status)->toBe('waiting')
        ->and(DB::table('audit_personal')->whereIn('value', ['02 5550 1234', '02 5550 4321', '0400 000 111', 'Prefers mornings', '10.0.0.7'])->count())->toBe(0)
        ->and(DB::table('audit_personal')->where('contact_id', $person->id)->where('value', 'Zebedee')->count())->toBeGreaterThan(0)
        ->and(DB::table('audit_personal')->where('contact_id', $person->id)->where('value', 'zq@example.test')->count())->toBeGreaterThan(0)
        ->and(DB::table('audit_personal')->where('contact_id', $person->id)->where('value', '1 Made-up Road')->count())->toBeGreaterThan(0)
        ->and(ChainCheck::run()->intact)->toBeTrue();

    $this->actingAs(Contact::factory()->inGroup('auditors')->create())->get('/audit')->assertOk()
        ->assertSee('Zebedee Quux')->assertDontSee('02 5550 4321')->assertDontSee('10.0.0.7');
});
