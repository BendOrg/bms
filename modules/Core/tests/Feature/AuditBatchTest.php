<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Audit\ChainCheck;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;

uses(RefreshDatabase::class);

function headQueries(callable $work): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $work();
    $count = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], '`audit_head`'))->count();
    DB::disableQueryLog();

    return $count;
}

it('writes the entries of a batch under one read and one write of the head', function () {
    AuditTrail::record('core', 'test', 'Before');

    $queries = headQueries(fn () => AuditTrail::batch(function () {
        foreach (range(1, 5) as $i) {
            AuditTrail::record('core', 'test', "In the batch {$i}");
        }
    }));

    $head = DB::table('audit_head')->sole();
    $last = AuditEntry::query()->orderByDesc('seq')->first();
    expect($queries)->toBe(2)
        ->and(AuditEntry::query()->pluck('seq')->all())->toBe([1, 2, 3, 4, 5, 6])
        ->and((int) $head->last_seq)->toBe(6)
        ->and($head->last_hash)->toBe($last->row_hash)
        ->and(ChainCheck::run()->intact)->toBeTrue();

    AuditTrail::record('core', 'test', 'After');
    expect(ChainCheck::run()->intact)->toBeTrue();
});

it('gives batch entries fingerprints of the same form as single writes', function () {
    $this->actingAs(Contact::factory()->create());
    AuditTrail::batch(function () {
        AuditTrail::record('core', 'test', 'One', null, ['a' => 1], ['a' => 2]);
        AuditTrail::record('core', 'test', 'Two');
    });

    foreach (AuditEntry::query()->with('personal')->orderBy('seq')->get() as $entry) {
        $digest = AuditTrail::personalDigest($entry->personal->pluck('digest', 'slot')->all());
        expect($entry->personal_digest)->toBe($digest)
            ->and($entry->row_hash)->toBe(AuditTrail::fingerprint(
                $entry->prev_hash, $entry->seq, Carbon::parse($entry->getRawOriginal('happened_at'))->format(AuditTrail::DATE_FORMAT),
                $entry->user_id, $entry->module, $entry->action, $entry->subject_type, $entry->subject_id,
                $entry->summary, $entry->before_values, $entry->after_values, $digest,
            ));
    }
    expect(ChainCheck::run()->intact)->toBeTrue();
});

it('writes the entries of audited saves in a batch', function () {
    AuditTrail::batch(function () {
        Contact::factory()->count(3)->create();
    });

    expect(ChainCheck::run()->intact)->toBeTrue()
        ->and((int) DB::table('audit_head')->value('last_seq'))->toBe(AuditEntry::query()->max('seq'));
});

it('keeps the chain when part of a batch is rolled back', function () {
    AuditTrail::batch(function () {
        AuditTrail::record('core', 'test', 'Kept');
        try {
            DB::transaction(function () {
                AuditTrail::record('core', 'test', 'Rolled back');
                DB::transaction(fn () => AuditTrail::record('core', 'test', 'Rolled back, inner'));
                throw new RuntimeException('stop');
            });
        } catch (RuntimeException) {
        }
        AuditTrail::record('core', 'test', 'Kept too');
    });

    expect(AuditEntry::query()->orderBy('seq')->pluck('summary', 'seq')->all())->toBe([1 => 'Kept', 2 => 'Kept too'])
        ->and(ChainCheck::run()->intact)->toBeTrue();
});

it('writes nothing when a batch fails, and leaves the trail as it was', function () {
    AuditTrail::record('core', 'test', 'Before');

    expect(fn () => AuditTrail::batch(function () {
        AuditTrail::record('core', 'test', 'Lost');
        throw new RuntimeException('stop');
    }))->toThrow(RuntimeException::class);

    AuditTrail::record('core', 'test', 'After');
    expect(AuditEntry::query()->orderBy('seq')->pluck('summary')->all())->toBe(['Before', 'After'])
        ->and(ChainCheck::run()->intact)->toBeTrue();
});

it('runs a batch inside a batch as part of it', function () {
    $result = AuditTrail::batch(function () {
        AuditTrail::record('core', 'test', 'Outer');
        AuditTrail::batch(fn () => AuditTrail::record('core', 'test', 'Inner'));

        return 'done';
    });

    expect($result)->toBe('done')
        ->and(AuditEntry::query()->count())->toBe(2)
        ->and((int) DB::table('audit_head')->value('last_seq'))->toBe(2)
        ->and(ChainCheck::run()->intact)->toBeTrue();
});
