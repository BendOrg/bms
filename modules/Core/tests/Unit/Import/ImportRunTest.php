<?php

use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Modules\Core\Import\ImportReport;
use Modules\Core\Import\ImportRun;
use Modules\Core\Import\OldBmsImporters;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\Contact;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('remembers and finds a new record by old table and id', function () {
    $run = new ImportRun(new Contact, new AccessGroup);
    $new = new Contact;
    $run->remember('people', 7, $new);

    expect($run->find('people', 7))->toBe($new)
        ->and($run->find('people', 8))->toBeNull()
        ->and($run->find('lots', 7))->toBeNull();
});

it('commits every 200 items in its own transaction', function () {
    $run = new ImportRun(new Contact, new AccessGroup);
    $begun = 0;
    Event::listen(TransactionBeginning::class, function () use (&$begun) {
        $begun++;
    });
    $seen = 0;

    $run->inBatches(range(1, 450), function (int $item) use (&$seen, &$begun) {
        $seen++;
        // 1-200 are in the first transaction, 201-400 in the second, 401-450 in the third.
        expect($begun)->toBe((int) ceil($item / 200));
    });

    expect($seen)->toBe(450)->and($begun)->toBe(3);
});

it('has the modules importers in a singleton registry', function () {
    expect(app(OldBmsImporters::class))->toBe(app(OldBmsImporters::class))
        ->and(app(OldBmsImporters::class)->all())->toBeArray();
});

it('counts what an import made', function () {
    $report = new ImportReport;
    $report->made('contacts', 2);
    $report->made('contacts', 3);
    $report->warning('careful');

    expect($report->counts())->toBe(['contacts' => 5])->and($report->warnings())->toBe(['careful'])->and($report->hasProblems())->toBeFalse();
});
