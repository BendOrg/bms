<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Audit\ChainCheck;
use Modules\Core\Audit\ChainCheckpoint;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;

uses(RefreshDatabase::class);

beforeEach(function () {
    ChainCheckpoint::forget();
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

    expect(ChainCheckpoint::get())->toMatchArray(['seq' => $count, 'hash' => latestFingerprint()])
        ->and(ChainCheckpoint::get()['whole_at'])->not->toBeNull();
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

it('leaves an older change to the check of the whole chain, on the page and nightly', function () {
    $old = AuditTrail::record('core', 'test', 'One');
    AuditTrail::record('core', 'test', 'Two');
    ChainCheck::current();
    DB::table('audit_entries')->where('seq', $old->seq)->update(['summary' => 'Changed']);

    $this->get('/audit')->assertOk()->assertSee('Chain intact', false);
    $this->get('/audit?check=whole')->assertOk()->assertSee("Chain broken at entry {$old->seq}: ", false);
    $this->artisan('bms:audit-check')->expectsOutputToContain("Chain broken at entry {$old->seq}")->assertExitCode(1);
});

it('checks the whole chain again when the checkpoint entry no longer carries its fingerprint', function () {
    AuditTrail::record('core', 'test', 'One');
    $last = AuditTrail::record('core', 'test', 'Two');
    ChainCheck::current();
    DB::table('audit_entries')->where('seq', $last->seq)->update(['row_hash' => str_repeat('b', 64)]);

    expect(ChainCheck::current()->intact)->toBeFalse();
});

it('says when the whole chain was last found intact', function () {
    $this->travelTo('2026-12-16 09:30:00');
    AuditTrail::record('core', 'test', 'One');
    $this->get('/audit')->assertSee('A check of the whole chain last found it intact on 16 Dec 2026, 09:30.', false);

    $this->travelTo('2026-12-17 10:00:00');
    AuditTrail::record('core', 'test', 'Two');
    $this->get('/audit')->assertSee('last found it intact on 16 Dec 2026, 09:30.', false);
    $this->get('/audit?check=whole')->assertSee('last found it intact on 17 Dec 2026, 10:00.', false);
});

it('notes the nightly check of the whole chain as the checkpoint', function () {
    AuditTrail::record('core', 'test', 'One');

    $this->artisan('bms:audit-check')->assertExitCode(0);

    expect(ChainCheckpoint::get())->toMatchArray(['seq' => AuditEntry::query()->count(), 'hash' => latestFingerprint()]);
});
