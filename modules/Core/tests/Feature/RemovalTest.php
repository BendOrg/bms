<?php

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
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
use Tests\Support\PolicyFixture;
use Tests\Support\RemovalFixture;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '3', 'core.groups_not_leaving' => '', 'core.roll_keep_years' => '7'], '2016-07-01');
});

it('refuses confirmation by the person who prepared it, even a system admin', function () {
    $admin = Contact::factory()->systemAdmin()->create();
    Contact::factory()->systemAdmin()->create();
    $person = RemovalFixture::person();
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
    $person = RemovalFixture::person();
    $request = RemovalFixture::prepared($person);
    $stale = RemovalRequest::query()->findOrFail($request->id);

    RemovalFixture::confirm($request);
    RemovalFixture::confirm($stale);

    expect(AuditEntry::query()->where('action', 'confirm')->count())->toBe(1)
        ->and(AuditEntry::query()->where('action', 'removed')->count())->toBe(1)
        ->and(AuditEntry::query()->where('action', 'login_change')->where('subject_id', $person->id)->count())->toBe(1)
        ->and($request->fresh()->status)->toBe('done');
});

it('removes an associate at once', function () {
    $person = RemovalFixture::person();
    // He acted for others and is named in entries: all of that text goes.
    $this->actingAs($person);
    AuditTrail::record('core', 'test', "{$person->auditRef()} did something.");
    $request = RemovalFixture::prepared($person);
    RemovalFixture::confirm($request);

    $person->refresh();
    expect($person->isRemoved())->toBeTrue()
        ->and($person->name)->toBe("Removed person {$person->id}")
        ->and($person->list_name)->toBe("Removed person {$person->id}")
        ->and($person->removal_request_id)->toBe($request->id)
        ->and($person->login)->toBe(LoginKind::None)
        ->and(AccessGroupMember::query()->current()->where('contact_id', $person->id)->count())->toBe(0);
    foreach (['first_name', 'last_name', 'organisation_name', 'email', 'login_email', 'confirmed_email', 'address', 'phone', 'mobile', 'notes', 'password', 'remember_token'] as $column) {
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

it('ends the log-in as BMS', function () {
    $person = RemovalFixture::person();
    DB::table('sessions')->insert(['id' => 'made-up-session', 'user_id' => $person->id, 'ip_address' => '10.0.0.1', 'payload' => '', 'last_activity' => time()]);
    DB::table('password_reset_tokens')->insert(['email' => 'zq@example.test', 'token' => 'made-up', 'created_at' => now()]);
    $request = RemovalFixture::prepared($person);
    RemovalFixture::confirm($request);

    $entry = AuditEntry::query()->where('action', 'login_change')->where('subject_id', $person->id)->sole();
    expect($entry->user_id)->toBeNull()
        ->and($entry->summary)->toBe("A log-in (User) was ended by BMS for removal request #{$request->id}.")
        ->and(DB::table('sessions')->where('user_id', $person->id)->count())->toBe(0)
        ->and(DB::table('password_reset_tokens')->where('email', 'zq@example.test')->count())->toBe(0)
        ->and(AccessGroupMember::query()->where('contact_id', $person->id)->sole()->withdrawal_reason)->toBe("Removal request #{$request->id}");
});

it('refuses a second open request', function () {
    $person = RemovalFixture::person();
    app(Removals::class)->ask($person, $person, 'on_page');

    expect(fn () => app(Removals::class)->ask($person, RemovalFixture::officer(), 'email'))->toThrow(ValidationException::class);
});

it('withdraws a request before confirmation only', function () {
    $person = RemovalFixture::person();
    $officer = RemovalFixture::officer();
    $this->actingAs($officer);
    $request = app(Removals::class)->ask($person, $person, 'on_page');
    app(Removals::class)->withdraw($request, $officer, 'Asked by mistake');

    expect($request->fresh()->status)->toBe('withdrawn')->and($request->fresh()->withdrawn_at)->not->toBeNull();

    $done = RemovalFixture::prepared(RemovalFixture::person('other@example.test'));
    RemovalFixture::confirm($done);
    expect(fn () => app(Removals::class)->withdraw($done, $officer, 'Too late'))->toThrow(ValidationException::class);
});

it('shows no "now" name for a removed actor on the audit trail', function () {
    $person = RemovalFixture::person();
    $this->actingAs($person);
    AuditTrail::record('core', 'test', 'Something happened.');
    RemovalFixture::confirm(RemovalFixture::prepared($person));

    $finance = Contact::factory()->inGroup('finance-team')->create();
    $this->actingAs($finance)->get('/audit')->assertOk()->assertSee("Removed person {$person->id}")->assertDontSee('Zebedee')->assertDontSee('(now');
});

it('keeps blocks on the addresses the person used, and wipes what ties an address to them', function () {
    $person = RemovalFixture::person();
    DB::table('sessions')->insert(['id' => 'made-up-session', 'user_id' => $person->id, 'ip_address' => '10.0.0.1', 'payload' => '', 'last_activity' => time()]);
    // An address from an audit entry he wrote, not from a session.
    $this->actingAs($person);
    request()->server->set('REMOTE_ADDR', '10.0.0.2');
    AuditTrail::record('core', 'test', 'He did something.');
    request()->server->set('REMOTE_ADDR', '127.0.0.1');
    $fromSession = IpBlock::query()->forceCreate(['ip_address' => '10.0.0.1', 'failures' => 10, 'blocked_until' => now()->addHour()]);
    $fromTrail = IpBlock::query()->forceCreate(['ip_address' => '10.0.0.2', 'failures' => 10, 'blocked_until' => now()->addHour()]);
    $request = RemovalFixture::prepared($person);
    RemovalFixture::confirm($request);

    // The blocks stay in force, address and all: nothing links them to the person any more.
    expect($fromSession->fresh()->withdrawn_at)->toBeNull()
        ->and($fromSession->fresh()->ip_address)->toBe('10.0.0.1')
        ->and($fromTrail->fresh()->withdrawn_at)->toBeNull()
        ->and($fromTrail->fresh()->ip_address)->toBe('10.0.0.2')
        ->and(DB::table('sessions')->where('user_id', $person->id)->count())->toBe(0)
        ->and(AuditPersonal::query()->where('contact_id', $person->id)->where('slot', 'ip')->whereNotNull('value')->count())->toBe(0)
        ->and(ChainCheck::run()->intact)->toBeTrue();
});

it('clears the addresses of failed log-ins and password requests for the person, and keeps the block they set off', function () {
    $person = RemovalFixture::person();
    // A guest typed his email from an address of their own: the email slot is his, the IP slot nobody's.
    auth()->logout();
    request()->server->set('REMOTE_ADDR', '10.0.0.5');
    $failed = AuditTrail::record('core', 'login_failed', 'Failed log-in for {email}.', personal: AuditTrail::emailSlot($person->email));
    request()->server->set('REMOTE_ADDR', '10.0.0.6');
    AuditTrail::record('core', 'login_failed', 'Failed log-in for {email}.', personal: AuditTrail::emailSlot('someone-else@example.test'));
    request()->server->set('REMOTE_ADDR', '127.0.0.1');
    $block = IpBlock::query()->forceCreate(['ip_address' => '10.0.0.5', 'failures' => 10, 'blocked_until' => now()->addHour()]);
    $request = RemovalFixture::prepared($person);
    RemovalFixture::confirm($request);

    $ipSlot = DB::table('audit_personal')->where('audit_entry_id', $failed->id)->where('slot', 'ip')->sole();
    expect($ipSlot->value)->toBeNull()
        ->and($ipSlot->digest)->not->toBeNull()
        ->and(DB::table('audit_personal')->where('value', '10.0.0.6')->count())->toBe(1)
        ->and($block->fresh()->withdrawn_at)->toBeNull()
        ->and($block->fresh()->ip_address)->toBe('10.0.0.5')
        ->and(ChainCheck::run()->intact)->toBeTrue();
});
