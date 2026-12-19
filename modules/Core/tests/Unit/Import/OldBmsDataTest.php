<?php

use Modules\Core\Import\ImportReport;
use Modules\Core\Import\OldBmsData;
use Tests\Support\OldBmsFixture;
use Tests\TestCase;

uses(TestCase::class);

function obdFolder(array $files): string
{
    $folder = sys_get_temp_dir().'/old-bms-data-'.bin2hex(random_bytes(6));
    mkdir($folder, 0700);
    foreach ($files as $name => $content) {
        file_put_contents("$folder/$name.csv", $content);
    }

    return $folder;
}

it('reads rows by header with NULL as null', function () {
    $rows = (new OldBmsData(OldBmsFixture::folder()))->rows('people');

    expect($rows)->not->toBeEmpty()
        ->and($rows[0]['first_name'])->toBe('Anna')
        ->and($rows[1]['phone'])->toBeNull()
        ->and($rows[1]['mobile'])->toBe('0400 000 102');
});

it('reports a missing file by name', function () {
    $report = new ImportReport;
    $ok = (new OldBmsData(obdFolder([])))->require('people', ['id'], $report);

    expect($ok)->toBeFalse()->and($report->problems()[0])->toContain('people');
});

it('reports a missing column by name', function () {
    $report = new ImportReport;
    $ok = (new OldBmsData(obdFolder(['people' => "id,first_name\n1,Anna\n"])))->require('people', ['id', 'email'], $report);

    expect($ok)->toBeFalse()
        ->and($report->problems())->toHaveCount(1)
        ->and($report->problems()[0])->toContain('email');
});

it('accepts a file with every column', function () {
    $report = new ImportReport;

    expect((new OldBmsData(OldBmsFixture::folder()))->require('people', ['id', 'email'], $report))->toBeTrue()
        ->and($report->hasProblems())->toBeFalse();
});

it('reports a Latin-1 line with file and line number', function () {
    $report = new ImportReport;
    $ok = (new OldBmsData(obdFolder(['people' => "id,first_name\n1,Anna\n2,Zo\xEB\n"])))->require('people', ['id'], $report);

    expect($ok)->toBeFalse()->and($report->problems())->toBe(['people line 3 is not UTF-8']);
});
