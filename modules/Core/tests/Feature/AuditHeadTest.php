<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Audit\ChainCheck;
use Modules\Core\Models\AuditEntry;

uses(RefreshDatabase::class);

it('reports an empty trail as intact', function () {
    $result = ChainCheck::run();

    expect($result->intact)->toBeTrue()
        ->and($result->checked)->toBe(0)
        ->and($result->latestHash)->toBeNull();
});

it('starts with a head row at seq 0 and 64 zeros', function () {
    $head = DB::table('audit_head')->sole();

    expect((int) $head->id)->toBe(1)
        ->and((int) $head->last_seq)->toBe(0)
        ->and($head->last_hash)->toBe(str_repeat('0', 64));
});

it('makes writers queue on the head row', function () {
    config(['database.connections.audit_other' => config('database.connections.'.config('database.default'))]);
    $other = DB::connection('audit_other');
    $headLock = 'select last_seq from audit_head where id = 1 for update nowait';

    $other->beginTransaction();
    $other->select($headLock);

    try {
        expect(fn () => DB::select($headLock))->toThrow(PDOException::class, 'Lock wait timeout');

        // record() itself waits on the head: with a one-second wait it gives up.
        DB::statement('set session innodb_lock_wait_timeout = 1');
        expect(fn () => AuditTrail::record('core', 'test', 'Blocked'))->toThrow(PDOException::class, 'Lock wait timeout');
    } finally {
        $other->commit();
        DB::statement('set session innodb_lock_wait_timeout = default');
        DB::purge('audit_other');
    }

    expect(DB::select($headLock))->toHaveCount(1);

    AuditTrail::record('core', 'test', 'After the other writer');
    expect(AuditEntry::pluck('seq')->all())->toBe([1])
        ->and(ChainCheck::run()->intact)->toBeTrue();
});
