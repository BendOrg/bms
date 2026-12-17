<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Audit\ChainCheck;
use Modules\Core\Audit\PersonalText;
use Modules\Core\Models\Contact;
use Modules\Core\Privacy\Removals;
use Tests\Support\PolicyFixture;

// #175: the fingerprint covers who owns each personal slot, and a wipe with no confirmed removal is reported.

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '3', 'core.groups_not_leaving' => '', 'core.roll_keep_years' => '7'], '2016-07-01');
});

function slotPerson(string $first = 'Zebedee'): Contact
{
    return Contact::factory()->create(['first_name' => $first, 'last_name' => 'Quux', 'email' => fake()->unique()->userName().'@example.test']);
}

it('breaks the chain when a slot is moved to another person', function () {
    $person = slotPerson();
    $other = slotPerson('Ophelia');
    $entry = AuditTrail::record('core', 'test', "{$person->auditRef()} did something.");
    expect(ChainCheck::run()->intact)->toBeTrue();

    DB::table('audit_personal')->where('audit_entry_id', $entry->id)->where('contact_id', $person->id)->update(['contact_id' => $other->id]);

    $result = ChainCheck::run();
    expect($result->intact)->toBeFalse()
        ->and($result->brokenAtSeq)->toBe($entry->seq)
        ->and($result->reason)->toBe('row_hash');
});

it('breaks the chain when a slot is given an owner, or loses it', function () {
    $person = slotPerson();
    $entry = AuditTrail::record('core', 'test', 'Typed {email}', null, null, null, ['email' => ['contact' => null, 'value' => 'nobody@example.test']]);
    DB::table('audit_personal')->where('audit_entry_id', $entry->id)->update(['contact_id' => $person->id]);
    expect(ChainCheck::run()->reason)->toBe('row_hash');

    DB::table('audit_personal')->where('audit_entry_id', $entry->id)->update(['contact_id' => null]);
    expect(ChainCheck::run()->intact)->toBeTrue();

    $owned = AuditTrail::record('core', 'test', 'Typed {email}', null, null, null, AuditTrail::contactEmailSlot($person));
    DB::table('audit_personal')->where('audit_entry_id', $owned->id)->update(['contact_id' => null]);
    expect(ChainCheck::run()->brokenAtSeq)->toBe($owned->seq);
});

it('tells a slot with no owner from one owned by a person in the digest', function () {
    $digest = str_repeat('d', 64);

    expect(AuditTrail::personalDigest([['slot' => 'email', 'contact_id' => null, 'digest' => $digest]]))
        ->not->toBe(AuditTrail::personalDigest([['slot' => 'email', 'contact_id' => 0, 'digest' => $digest]]))
        ->and(AuditTrail::personalDigest([['slot' => 'email', 'contact_id' => 12, 'digest' => $digest]]))
        ->toBe(hash('sha256', json_encode([['email', 12, $digest]])))
        ->and(AuditTrail::personalDigest([['slot' => 'email', 'contact_id' => null, 'digest' => $digest]]))
        ->toBe(hash('sha256', json_encode([['email', null, $digest]])));
});

it('reports a wiped slot whose owner has no confirmed removal, apart from the chain', function () {
    $person = slotPerson();
    $entry = AuditTrail::record('core', 'test', "{$person->auditRef()} did something.");
    PersonalText::wipe($person->id);

    // Every slot the person owns is reported, the one in this entry among them (the entry that made them too).
    $wipes = ChainCheck::wipesWithoutRemoval();
    expect(ChainCheck::run()->intact)->toBeTrue()
        ->and($wipes)->not->toBeEmpty()
        ->and(collect($wipes)->pluck('contact_id')->unique()->all())->toBe([$person->id])
        ->and($wipes)->toContain(['seq' => $entry->seq, 'slot' => "contact:{$person->id}", 'contact_id' => $person->id])
        ->and(ChainCheck::wipesLine($wipes))->toContain("entry {$wipes[0]['seq']}");

    $this->artisan('bms:audit-check')
        ->expectsOutputToContain('Chain intact')
        ->expectsOutputToContain('wiped without a confirmed removal')
        ->assertExitCode(1);

    $this->actingAs(Contact::factory()->inGroup('auditors')->create())->get('/audit')->assertOk()
        ->assertSee('wiped without a confirmed removal');
});

it('also reports a value blanked by hand without the wipe mark', function () {
    $person = slotPerson();
    $entry = AuditTrail::record('core', 'test', "{$person->auditRef()} did something.");
    DB::table('audit_personal')->where('audit_entry_id', $entry->id)->update(['value' => null, 'salt' => null]);

    expect(ChainCheck::wipesWithoutRemoval())->toBe([['seq' => $entry->seq, 'slot' => "contact:{$person->id}", 'contact_id' => $person->id]]);
});

it('does not report the wipes of a confirmed removal, and keeps the chain intact', function () {
    $person = slotPerson();
    $this->actingAs($person);
    AuditTrail::record('core', 'test', "{$person->auditRef()} did something.");
    $removals = app(Removals::class);
    $request = $removals->ask($person, $person, 'on_page');
    $removals->prepare($request, Contact::factory()->inGroup('admin-team')->create());
    $confirmer = Contact::factory()->inGroup('admin-team')->create();
    $this->actingAs($confirmer);
    $removals->confirm($request, $confirmer);

    $owned = DB::table('audit_personal')->where('contact_id', $person->id);
    expect($request->fresh()->status)->toBe('done')
        ->and((clone $owned)->count())->toBeGreaterThan(0)
        ->and((clone $owned)->whereNotNull('value')->count())->toBe(0)
        ->and(ChainCheck::run()->intact)->toBeTrue()
        ->and(ChainCheck::wipesWithoutRemoval())->toBe([]);

    $this->artisan('bms:audit-check')->assertExitCode(0);
    $this->actingAs(Contact::factory()->inGroup('auditors')->create())->get('/audit')->assertOk()
        ->assertSee('(written since the last check) intact')->assertDontSee('wiped without a confirmed removal');
});

it('does not report wiped addresses that belong to nobody', function () {
    $entry = AuditTrail::record('core', 'test', 'Typed {email}', null, null, null, ['email' => ['contact' => null, 'value' => 'nobody@example.test']]);
    DB::table('audit_personal')->where('audit_entry_id', $entry->id)->update(['value' => null, 'salt' => null, 'wiped_at' => now()]);

    expect(ChainCheck::run()->intact)->toBeTrue()
        ->and(ChainCheck::wipesWithoutRemoval())->toBe([]);
});
