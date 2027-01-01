<?php

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Access\LoginKind;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Audit\ChainCheck;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Privacy\Removals;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Tests\Support\PolicyFixture;
use Tests\Support\RemovalFixture;

// Removing a person whose data Register keeps (#142: moved from Core's RemovalTest).

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    RemovalFixture::keepYears();
});

it('refuses to confirm while a blocker remains', function () {
    $person = RemovalFixture::person();
    Occupancy::factory()->create(['contact_id' => $person->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);
    $request = RemovalFixture::prepared($person);

    expect(fn () => RemovalFixture::confirm($request))->toThrow(ValidationException::class);

    expect($request->fresh()->status)->toBe('prepared')
        ->and($person->fresh()->phone)->toBe('02 5550 1234')
        ->and(AuditEntry::query()->where('action', 'confirm')->count())->toBe(0);
});

it('keeps roll data of an owner and wipes the rest', function () {
    $person = RemovalFixture::person();
    LotOwner::factory()->create(['contact_id' => $person->id, 'owned_from' => '2015-01-01', 'owned_to' => '2020-06-30']);
    $request = RemovalFixture::prepared($person);
    RemovalFixture::confirm($request);

    $person->refresh();
    expect($person->phone)->toBeNull()->and($person->mobile)->toBeNull()
        ->and($person->notes)->toBeNull()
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
    $person = RemovalFixture::person();
    $lot = Lot::factory()->create();
    // Another owner receives the invoices, so nothing blocks; he still owns the lot.
    LotOwner::factory()->create(['lot_id' => $lot->id, 'owned_from' => '2015-01-01']);
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $person->id, 'owned_from' => '2015-01-01']);
    LotOwner::factory()->create(['contact_id' => $person->id, 'owned_from' => '2010-01-01', 'owned_to' => '2014-12-31']);
    $request = RemovalFixture::prepared($person);
    RemovalFixture::confirm($request);

    expect($request->fresh()->status)->toBe('waiting')->and($request->fresh()->roll_until)->toBeNull();
});

it('waits for bills until Finance Team says they are settled', function () {
    $person = RemovalFixture::person();
    Occupancy::factory()->create(['contact_id' => $person->id, 'role' => 'family', 'moved_in' => '2020-01-01', 'moved_out' => '2026-06-01', 'receives_bills' => true]);
    $request = RemovalFixture::prepared($person);
    RemovalFixture::confirm($request);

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

it('hides a removed person from pickers but not from history', function () {
    $person = RemovalFixture::person();
    $household = Household::factory()->create();
    Occupancy::factory()->create(['household_id' => $household->id, 'contact_id' => $person->id, 'role' => 'family', 'moved_in' => '2020-01-01', 'moved_out' => '2026-01-01']);
    $request = RemovalFixture::prepared($person);
    // A family member who never got bills goes at once.
    RemovalFixture::confirm($request);
    expect($person->fresh()->isRemoved())->toBeTrue();

    expect(Contact::current()->whereKey($person->id)->exists())->toBeFalse();

    $officer = Contact::factory()->inGroup('admin-team')->create();
    $this->actingAs($officer)->get('/contacts')->assertOk()->assertDontSee("Removed person {$person->id}")->assertDontSee('Zebedee');
    $this->actingAs($officer)->followingRedirects()->get("/register/lots/{$household->lot_id}")->assertOk()->assertSee("Removed person {$person->id}")->assertDontSee('Zebedee');
});

it('withdraws the care of the person, so no carer acts for them', function () {
    $carer = Contact::factory()->create();
    $person = RemovalFixture::person();
    $link = CarerLink::factory()->create(['contact_id' => $person->id, 'carer_contact_id' => $carer->id, 'from' => '2020-01-01']);
    $ended = CarerLink::factory()->create(['contact_id' => $person->id, 'carer_contact_id' => Contact::factory()->create()->id, 'from' => '2018-01-01', 'to' => '2019-01-01']);
    $request = RemovalFixture::prepared($person);
    RemovalFixture::confirm($request);

    $entry = AuditEntry::query()->where('subject_type', $link->getMorphClass())->where('subject_id', $link->id)->where('action', 'withdraw')->sole();
    expect($link->fresh()->withdrawn_at)->not->toBeNull()
        ->and($link->fresh()->withdrawal_reason)->toBe("Removal request #{$request->id}")
        // The reason sits in the person's slot, so it went with the rest of their text.
        ->and($entry->summary)->toBe("CarerLink #{$link->id} withdrawn: {reason}")
        ->and($entry->user_id)->toBeNull()
        ->and($ended->fresh()->withdrawn_at)->toBeNull()
        ->and($carer->fresh()->isCarerOf($person->fresh()))->toBeFalse();
});

it('refuses a removed person in the forms that pick someone', function () {
    $person = RemovalFixture::person();
    RemovalFixture::confirm(RemovalFixture::prepared($person));
    expect($person->fresh()->isRemoved())->toBeTrue();
    $finance = Contact::factory()->inGroup('finance-team')->create();
    $this->actingAs($finance);

    $this->post('/work-hours/exemptions', ['contact_id' => $person->id, 'from' => '2027-01-01', 'to' => '', 'share' => '0.5', 'decision_ref' => 'CC 3 Mar 2027'])
        ->assertSessionHasErrors('contact_id');
    // Logging a sheet reads wh.paper_sheet_log_days (#202).
    PolicyFixture::accept('work-contributions', ['wh.paper_sheet_log_days' => '7']);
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

it('wipes the phones and addresses of a waiting owner from the trail at once, and keeps the name', function () {
    $person = RemovalFixture::person();
    LotOwner::factory()->create(['contact_id' => $person->id, 'owned_from' => '2015-01-01', 'owned_to' => '2020-06-30']);
    $this->actingAs($person);
    request()->server->set('REMOTE_ADDR', '10.0.0.7');
    AuditTrail::record('core', 'test', "{$person->auditRef()} did something.");
    request()->server->set('REMOTE_ADDR', '127.0.0.1');
    $person->phone = '02 5550 4321';
    $person->save();
    $request = RemovalFixture::prepared($person);
    RemovalFixture::confirm($request);

    expect($request->fresh()->status)->toBe('waiting')
        ->and(DB::table('audit_personal')->whereIn('value', ['02 5550 1234', '02 5550 4321', '0400 000 111', 'Prefers mornings', '10.0.0.7'])->count())->toBe(0)
        ->and(DB::table('audit_personal')->where('contact_id', $person->id)->where('value', 'Zebedee')->count())->toBeGreaterThan(0)
        ->and(DB::table('audit_personal')->where('contact_id', $person->id)->where('value', 'zq@example.test')->count())->toBeGreaterThan(0)
        ->and(DB::table('audit_personal')->where('contact_id', $person->id)->where('value', '1 Made-up Road')->count())->toBeGreaterThan(0)
        ->and(ChainCheck::run()->intact)->toBeTrue();

    $this->actingAs(Contact::factory()->inGroup('auditors')->create())->get('/audit')->assertOk()
        ->assertSee('Zebedee Quux')->assertDontSee('02 5550 4321')->assertDontSee('10.0.0.7');
});
