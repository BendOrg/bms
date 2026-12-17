<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Audit\ChainCheck;
use Modules\Core\Audit\ChainCheckpoint;
use Modules\Core\Audit\PersonalText;
use Modules\Core\Mail\AuditTrailBroken;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;

beforeEach(function () {
    $this->actingAs(Contact::factory()->inGroup('auditors')->create());
});

function latestFingerprint(): string
{
    return AuditEntry::query()->orderByDesc('seq')->value('row_hash');
}

it('checks the whole chain when there is no checkpoint, and keeps one', function () {
    AuditTrail::record('core', 'test', 'One');
    AuditTrail::record('core', 'test', 'Two');
    $count = AuditEntry::query()->count();

    $this->get('/audit')->assertOk()->assertSee("Chain intact ({$count} entries", false);

    expect(ChainCheckpoint::get())->toBe(['seq' => $count, 'hash' => latestFingerprint()])
        ->and(ChainCheckpoint::whole())->toMatchArray(['intact' => true]);
});

it('checks only the entries written since the checkpoint, and counts the whole chain', function () {
    AuditTrail::record('core', 'test', 'One');
    ChainCheck::current();
    $from = ChainCheckpoint::get()['seq'];
    AuditTrail::record('core', 'test', 'Two');
    AuditTrail::record('core', 'test', 'Three');

    DB::enableQueryLog();
    $result = ChainCheck::current();
    $read = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'from `audit_entries` where `seq` >='));
    DB::disableQueryLog();

    expect($result->intact)->toBeTrue()
        ->and($result->checked)->toBe(AuditEntry::query()->count())
        ->and($result->latestHash)->toBe(latestFingerprint())
        ->and($read->first()['bindings'][0])->toBe($from + 1)
        ->and(ChainCheckpoint::get()['seq'])->toBe(AuditEntry::query()->count());
});

it('finds a change to an entry written since the checkpoint', function () {
    AuditTrail::record('core', 'test', 'One');
    ChainCheck::current();
    $entry = AuditTrail::record('core', 'test', 'Two');
    DB::table('audit_entries')->where('seq', $entry->seq)->update(['summary' => 'Changed']);

    $this->get('/audit')->assertOk()->assertSee("Chain broken at entry {$entry->seq}: ", false);
    expect(ChainCheckpoint::get()['seq'])->toBe($entry->seq - 1);
});

// The page checks only the entries since the checkpoint, and says so: it never reads "Chain intact" for
// entries it did not check (#168). An older change is found by the check of the whole chain.
it('says the page checked only the entries since the last check, and leaves an older change to the whole check', function () {
    $old = AuditTrail::record('core', 'test', 'One');
    AuditTrail::record('core', 'test', 'Two');
    ChainCheck::current();
    DB::table('audit_entries')->where('seq', $old->seq)->update(['summary' => 'Changed']);
    $count = AuditEntry::query()->count();

    $this->get('/audit')->assertOk()->assertDontSee('Chain intact', false)
        ->assertSee("No entries written since the last check ({$count} entries in all, latest fingerprint", false);
    AuditTrail::record('core', 'test', 'Three');
    $this->get('/audit')->assertOk()->assertDontSee('Chain intact', false)
        ->assertSee('Entries '.($count + 1).' to '.($count + 1).' (written since the last check) intact', false);
    $this->artisan('bms:audit-check')->expectsOutputToContain("Chain broken at entry {$old->seq}")->assertExitCode(1);
});

it('checks the whole chain every night, notes what it found for the page, and fails only when it cannot run', function () {
    $old = AuditTrail::record('core', 'test', 'One');
    AuditTrail::record('core', 'test', 'Two');
    ChainCheck::current();
    DB::table('audit_entries')->where('seq', $old->seq)->update(['summary' => 'Changed']);

    Mail::fake();
    config(['bms.ops_email' => ['ops@example.test']]);

    // The run itself succeeds; the break goes to the operations address in a mail of its own (#168).
    $this->artisan('bms:audit-check --record-only')->expectsOutputToContain("Chain broken at entry {$old->seq}")->assertExitCode(0);

    Mail::assertSent(AuditTrailBroken::class, fn (AuditTrailBroken $mail) => $mail->hasTo('ops@example.test')
        && $mail->lines === ["Chain broken at entry {$old->seq}: the entry was changed after it was written"]);

    expect(ChainCheckpoint::whole())->toMatchArray(['intact' => false]);
    $this->get('/audit')->assertOk()->assertSee("Chain broken at entry {$old->seq}: ", false);
});

it('lists wipes without a removal from the check of the whole chain only, not on every view', function () {
    $person = Contact::factory()->create();
    AuditTrail::record('core', 'test', "{$person->auditRef()} did something.");
    ChainCheck::current(whole: true);
    PersonalText::wipe($person->id);

    DB::enableQueryLog();
    $this->get('/audit')->assertOk()->assertDontSee('wiped without a confirmed removal', false);
    $joins = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'from `audit_personal` inner join'));
    DB::disableQueryLog();
    expect($joins)->toBeEmpty();

    Mail::fake();
    config(['bms.ops_email' => ['ops@example.test']]);
    $this->artisan('bms:audit-check --record-only')->expectsOutputToContain('wiped without a confirmed removal')->assertExitCode(0);
    Mail::assertSent(AuditTrailBroken::class, fn (AuditTrailBroken $mail) => $mail->lines !== [] && str_contains(implode(' ', $mail->lines), "contact {$person->id}"));
    $this->get('/audit')->assertOk()->assertSee('wiped without a confirmed removal', false);
});

it('keeps showing a break the check of the whole chain found, and checks the whole chain while it stands', function () {
    $old = AuditTrail::record('core', 'test', 'One');
    AuditTrail::record('core', 'test', 'Two');
    ChainCheck::current();
    DB::table('audit_entries')->where('seq', $old->seq)->update(['summary' => 'Changed']);

    $this->artisan('bms:audit-check')->assertExitCode(1);

    expect(ChainCheckpoint::whole())->toMatchArray(['intact' => false, 'line' => "Chain broken at entry {$old->seq}: the entry was changed after it was written"]);
    $this->get('/audit')->assertOk()
        ->assertSee("Chain broken at entry {$old->seq}: ", false)
        ->assertSee('found it broken, so this page checks the whole chain each time it opens.', false);
    $this->get('/audit?check=whole')->assertOk()->assertSee("Chain broken at entry {$old->seq}: ", false);
});

it('keeps the checkpoint when the cache is cleared', function () {
    AuditTrail::record('core', 'test', 'One');
    $this->artisan('bms:audit-check')->assertExitCode(0);

    Cache::flush();

    expect(ChainCheckpoint::get())->toBe(['seq' => AuditEntry::query()->count(), 'hash' => latestFingerprint()])
        ->and(ChainCheckpoint::whole()['intact'])->toBeTrue();
});

it('writes no audit entry for the checkpoint', function () {
    AuditTrail::record('core', 'test', 'One');
    $count = AuditEntry::query()->count();

    ChainCheck::current(whole: true);
    ChainCheck::current();

    expect(AuditEntry::query()->count())->toBe($count);
});

it('checks the whole chain again when the checkpoint entry no longer carries its fingerprint', function () {
    AuditTrail::record('core', 'test', 'One');
    $last = AuditTrail::record('core', 'test', 'Two');
    ChainCheck::current();
    DB::table('audit_entries')->where('seq', $last->seq)->update(['row_hash' => str_repeat('b', 64)]);

    expect(ChainCheck::current()->intact)->toBeFalse();
});

it('says when the whole chain was last checked, and what the check found', function () {
    $this->travelTo('2026-12-16 09:30:00');
    AuditTrail::record('core', 'test', 'One');
    $this->get('/audit')->assertSee('The last check of the whole chain, on 16 Dec 2026, 09:30, found it intact.', false);

    $this->travelTo('2026-12-17 10:00:00');
    AuditTrail::record('core', 'test', 'Two');
    $this->get('/audit')->assertSee('on 16 Dec 2026, 09:30, found it intact.', false);
    $this->get('/audit?check=whole')->assertSee('on 17 Dec 2026, 10:00, found it intact.', false);
});

it('notes the nightly check of the whole chain as the checkpoint', function () {
    AuditTrail::record('core', 'test', 'One');

    $this->artisan('bms:audit-check')->assertExitCode(0);

    expect(ChainCheckpoint::get())->toBe(['seq' => AuditEntry::query()->count(), 'hash' => latestFingerprint()])
        ->and(ChainCheckpoint::whole()['intact'])->toBeTrue();
});

it('mails nobody when the nightly check finds the chain intact, or when run by hand', function () {
    Mail::fake();
    config(['bms.ops_email' => ['ops@example.test']]);
    AuditTrail::record('core', 'test', 'One');

    $this->artisan('bms:audit-check --record-only')->assertExitCode(0);
    $old = AuditTrail::record('core', 'test', 'Two');
    DB::table('audit_entries')->where('seq', $old->seq)->update(['summary' => 'Changed']);
    $this->artisan('bms:audit-check')->assertExitCode(1);

    Mail::assertNothingSent();
});

it('logs a break the nightly check found when no operations address is set', function () {
    Mail::fake();
    Log::spy();
    config(['bms.ops_email' => []]);
    $old = AuditTrail::record('core', 'test', 'One');
    DB::table('audit_entries')->where('seq', $old->seq)->update(['summary' => 'Changed']);

    $this->artisan('bms:audit-check --record-only')->assertExitCode(0);

    Mail::assertNothingSent();
    Log::shouldHaveReceived('error')->withArgs(fn (string $message) => str_contains($message, 'no operations address is set'))->once();
});
