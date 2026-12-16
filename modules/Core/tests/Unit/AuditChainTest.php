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
        ->and($result->latestHash)->toBe(AuditEntry::where('seq', 3)->value('row_hash'))
        ->and(DB::table('audit_head')->value('last_seq'))->toBe(3)
        ->and(DB::table('audit_head')->value('last_hash'))->toBe($result->latestHash);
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
        2, $e->happened_at->format('Y-m-d H:i:s'), null, null, 'core', 'test', null, null, 'Second entry',
        ['a' => ['x' => 'ü/', 'y' => 2], 'b' => 1], ['a' => 3], $e->personal_digest,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $triples = $e->personal()->orderBy('slot')->get()->map(fn ($p) => [$p->slot, $p->contact_id, $p->digest])->all();

    expect($e->personal_digest)->toBe(hash('sha256', json_encode($triples)))
        ->and($e->row_hash)->toBe(hash('sha256', $e->prev_hash."\n".$payload));
});

// Pinned before the squash of #174, so a change to the format shows here and not on a live trail.
it('keeps the fingerprint format of entries with and without personal text', function () {
    $genesis = AuditTrail::GENESIS_HASH;

    expect(AuditTrail::fingerprint($genesis, 1, '2026-12-16 10:00:00', 7, 'core', 'test', 'contact', 12, '{p} joined',
        ['b' => 1, 'a' => ['y' => 2, 'x' => 'é/']], ['a' => null], str_repeat('d', 64)))
        ->toBe('6c7e19124192660ed568762309544aec524e0de5184ec9dd3582acf0d92edf97')
        ->and(AuditTrail::fingerprint($genesis, 2, '2026-12-16 10:00:00', null, 'wh', 'mint', null, null, 'Period minted', null, null, null))
        ->toBe('5ed865901b5ed0b6ee85c05e5078b7d9acfa10c3884fe075cbb26c41056eecde');
});

// Pinned when the owner of each slot came into the digest (#175), so a change to it shows here.
it('keeps the personal digest format, owner included', function () {
    expect(AuditTrail::personalDigest([
        ['slot' => 'ip', 'contact_id' => null, 'digest' => str_repeat('b', 64)],
        ['slot' => 'actor_name', 'contact_id' => '7', 'digest' => str_repeat('a', 64)],
    ]))->toBe('32f1d224c95a8a2f87de2056ef20da6849b1e0b647d9aaf36cef2aefd2820680')
        ->and(AuditTrail::personalDigest([]))->toBeNull();
});

it('detects a changed summary', function () {
    DB::table('audit_entries')->where('seq', 2)->update(['summary' => 'Something else']);

    $result = ChainCheck::run();

    expect($result->intact)->toBeFalse()
        ->and($result->brokenAtSeq)->toBe(2)
        ->and($result->reason)->toBe('row_hash')
        ->and($result->checked)->toBe(1);
});

it('detects a changed first entry', function () {
    DB::table('audit_entries')->where('seq', 1)->update(['summary' => 'Something else']);

    $result = ChainCheck::run();

    expect($result->brokenAtSeq)->toBe(1)
        ->and($result->reason)->toBe('row_hash')
        ->and($result->checked)->toBe(0);
});

it('detects a changed last entry', function () {
    DB::table('audit_entries')->where('seq', 3)->update(['summary' => 'Something else']);

    $result = ChainCheck::run();

    expect($result->brokenAtSeq)->toBe(3)
        ->and($result->reason)->toBe('row_hash')
        ->and($result->checked)->toBe(2);
});

it('detects a removed last entry through the head', function () {
    $id = DB::table('audit_entries')->where('seq', 3)->value('id');
    DB::table('audit_personal')->where('audit_entry_id', $id)->delete();
    DB::table('audit_entries')->where('id', $id)->delete();

    $result = ChainCheck::run();

    expect($result->intact)->toBeFalse()
        ->and($result->brokenAtSeq)->toBe(3)
        ->and($result->reason)->toBe('head')
        ->and($result->checked)->toBe(2);
});

it('detects a head that disagrees with the last entry', function () {
    DB::table('audit_head')->where('id', 1)->update(['last_hash' => str_repeat('c', 64)]);

    expect(ChainCheck::run()->reason)->toBe('head');
});

it('treats a stored value that is not a JSON array as changed content', function () {
    DB::table('audit_entries')->where('seq', 2)->update(['after_values' => '"text"']);

    $result = ChainCheck::run();

    expect($result->brokenAtSeq)->toBe(2)
        ->and($result->reason)->toBe('row_hash');
});

it('keeps lists in their order while sorting keys', function () {
    $list = ['k', 'j', 'i', 'h', 'g', 'f', 'e', 'd', 'c', 'b', 'a'];
    $entry = AuditTrail::record('core', 'test', 'List', null, null, ['z' => $list, 'a' => [['b' => 1, 'a' => 2]]]);

    $payload = json_encode([
        4, $entry->happened_at->format('Y-m-d H:i:s'), null, null, 'core', 'test', null, null, 'List',
        null, ['a' => [['a' => 2, 'b' => 1]], 'z' => $list], $entry->personal_digest,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    expect($entry->fresh()->after_values['z'])->toBe($list)
        ->and($entry->row_hash)->toBe(hash('sha256', $entry->prev_hash."\n".$payload))
        ->and(ChainCheck::run()->intact)->toBeTrue();
});

it('detects a removed entry as a gap', function () {
    $id = DB::table('audit_entries')->where('seq', 2)->value('id');
    DB::table('audit_personal')->where('audit_entry_id', $id)->delete();
    DB::table('audit_entries')->where('id', $id)->delete();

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
    AuditEntry::first()->forceFill(['summary' => 'changed'])->save();
})->throws(AuditTrailIsAppendOnly::class);

it('refuses to save a changed entry', function () {
    $entry = AuditEntry::first();
    $entry->summary = 'changed';
    $entry->save();
})->throws(AuditTrailIsAppendOnly::class);

it('refuses to increment or decrement an entry', function (string $method) {
    $entry = AuditEntry::first();

    str_ends_with($method, 'Each') ? $entry->{$method}(['seq' => 1]) : $entry->{$method}('seq');
})->with(['increment', 'decrement', 'incrementEach', 'decrementEach', 'incrementQuietly'])->throws(AuditTrailIsAppendOnly::class);

it('refuses to delete an entry', function () {
    AuditEntry::first()->delete();
})->throws(AuditTrailIsAppendOnly::class);

it('finds an anchored fingerprint in the chain', function () {
    $latest = ChainCheck::run()->latestHash;

    expect(ChainCheck::contains($latest))->toBeTrue()
        ->and(ChainCheck::contains(strtoupper($latest)))->toBeTrue()
        ->and(ChainCheck::contains(str_repeat('a', 64)))->toBeFalse();
});
