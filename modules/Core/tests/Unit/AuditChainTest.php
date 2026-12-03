<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Audit\AuditTrailIsAppendOnly;
use Modules\Core\Audit\ChainCheck;
use Modules\Core\Models\AuditEntry;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    AuditTrail::record('core', 'test', 'First entry');
    AuditTrail::record('core', 'test', 'Second entry', null, ['b' => 1, 'a' => ['y' => 2, 'x' => 'ü/']], ['a' => 3]);
    AuditTrail::record('core', 'test', 'Third entry');
});

it('verifies an untouched chain as intact', function () {
    $result = ChainCheck::run();

    expect($result->intact)->toBeTrue()
        ->and($result->checked)->toBe(3)
        ->and($result->brokenAtSeq)->toBeNull()
        ->and($result->reason)->toBeNull()
        ->and($result->latestHash)->toBe(AuditEntry::where('seq', 3)->value('row_hash'));
});

it('starts the chain at seq 1 with a zero prev_hash', function () {
    $first = AuditEntry::orderBy('seq')->first();

    expect($first->seq)->toBe(1)
        ->and($first->prev_hash)->toBe(str_repeat('0', 64));
});

it('links each entry to the one before it', function () {
    $entries = AuditEntry::orderBy('seq')->get();

    expect($entries->pluck('seq')->all())->toBe([1, 2, 3])
        ->and($entries[1]->prev_hash)->toBe($entries[0]->row_hash)
        ->and($entries[2]->prev_hash)->toBe($entries[1]->row_hash);
});

it('computes the fingerprint exactly as specified', function () {
    $e = AuditEntry::where('seq', 2)->first();
    $payload = json_encode([
        2, $e->happened_at->format('Y-m-d H:i:s'), null, $e->ip, 'core', 'test', null, null, 'Second entry',
        ['a' => ['x' => 'ü/', 'y' => 2], 'b' => 1], ['a' => 3],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    expect($e->row_hash)->toBe(hash('sha256', $e->prev_hash."\n".$payload));
});

it('detects a changed summary', function () {
    DB::table('audit_entries')->where('seq', 2)->update(['summary' => 'Something else']);

    $result = ChainCheck::run();

    expect($result->intact)->toBeFalse()
        ->and($result->brokenAtSeq)->toBe(2)
        ->and($result->reason)->toBe('row_hash')
        ->and($result->checked)->toBe(1);
});

it('detects a removed entry as a gap', function () {
    DB::table('audit_entries')->where('seq', 2)->delete();

    $result = ChainCheck::run();

    expect($result->intact)->toBeFalse()
        ->and($result->brokenAtSeq)->toBe(3)
        ->and($result->reason)->toBe('gap');
});

it('detects a prev_hash that does not follow on', function () {
    DB::table('audit_entries')->where('seq', 3)->update(['prev_hash' => str_repeat('b', 64)]);

    $result = ChainCheck::run();

    expect($result->brokenAtSeq)->toBe(3)
        ->and($result->reason)->toBe('prev_hash');
});

it('checks from a given seq onwards', function () {
    $result = ChainCheck::run(2);

    expect($result->intact)->toBeTrue()
        ->and($result->checked)->toBe(2);
});

it('refuses to update an entry', function () {
    AuditEntry::first()->update(['summary' => 'changed']);
})->throws(AuditTrailIsAppendOnly::class);

it('refuses to save a changed entry', function () {
    $entry = AuditEntry::first();
    $entry->summary = 'changed';
    $entry->save();
})->throws(AuditTrailIsAppendOnly::class);

it('refuses to delete an entry', function () {
    AuditEntry::first()->delete();
})->throws(AuditTrailIsAppendOnly::class);

it('finds an anchored fingerprint in the chain', function () {
    $latest = ChainCheck::run()->latestHash;

    expect(ChainCheck::contains($latest))->toBeTrue()
        ->and(ChainCheck::contains(strtoupper($latest)))->toBeTrue()
        ->and(ChainCheck::contains(str_repeat('a', 64)))->toBeFalse();
});
