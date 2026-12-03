<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Models\AuditEntry;

uses(RefreshDatabase::class);

it('prints the result and latest fingerprint and exits 0 when intact', function () {
    AuditTrail::record('core', 'test', 'One');
    $latest = AuditEntry::query()->orderByDesc('seq')->value('row_hash');

    $this->artisan('bms:audit-check')
        ->expectsOutputToContain('Chain intact (1 entries')
        ->expectsOutputToContain("Latest fingerprint: {$latest}")
        ->assertExitCode(0);
});

it('exits 1 when a row was tampered with', function () {
    AuditTrail::record('core', 'test', 'One');
    AuditTrail::record('core', 'test', 'Two');
    DB::table('audit_entries')->where('seq', 2)->update(['summary' => 'Changed']);

    $this->artisan('bms:audit-check')->expectsOutputToContain('Chain broken at entry 2')->assertExitCode(1);
});

it('reports a known fingerprint as contained', function () {
    $entry = AuditTrail::record('core', 'test', 'One');

    $this->artisan('bms:audit-check', ['fingerprint' => $entry->row_hash])
        ->expectsOutputToContain('is in the chain')->assertExitCode(0);
});

it('exits 1 for an unknown fingerprint', function () {
    AuditTrail::record('core', 'test', 'One');

    $this->artisan('bms:audit-check', ['fingerprint' => str_repeat('a', 64)])
        ->expectsOutputToContain('is NOT in the chain')->assertExitCode(1);
});
