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

it('warns of text that was encoded twice, with a count and the first line', function () {
    $report = new ImportReport;
    $ok = (new OldBmsData(obdFolder(['people' => "id,first_name\n1,Anna\n2,Zo\u{00C3}\u{00AB}\n3,Bob\u{00E2}\u{20AC}\u{2122}s\n4,Zoë\n"])))->require('people', ['id'], $report);

    expect($ok)->toBeTrue()
        ->and($report->problems())->toBe([])
        ->and($report->warnings())->toBe(['people has 2 lines with text that looks encoded twice (such as "Ã«" for "ë"), the first on line 3. Export it again as utf-8 and look at those names before the write.']);
});

it('does not warn of plain accented text', function () {
    $report = new ImportReport;
    (new OldBmsData(obdFolder(['people' => "id,first_name\n1,Zoë\n2,Ãlvaro\n3,Renée\n"])))->require('people', ['id'], $report);

    expect($report->warnings())->toBe([]);
});

it('reads a quoted field with a comma, an embedded newline and a doubled quote', function () {
    $data = new OldBmsData(obdFolder(['t' => "id,note,x\n1,\"a, b\",NULL\n2,\"two\nlines \"\"q\"\"\",y\n"]));
    $report = new ImportReport;

    expect($data->require('t', ['id'], $report))->toBeTrue()
        ->and($data->rows('t'))->toBe([
            ['id' => '1', 'note' => 'a, b', 'x' => null],
            ['id' => '2', 'note' => "two\nlines \"q\"", 'x' => 'y'],
        ]);
});

it('reads lines ended by a carriage return alone, as phpMyAdmin may export them', function () {
    $data = new OldBmsData(obdFolder(['t' => "id,x\r1,\"a\rb\"\r2,c\r"]));
    $report = new ImportReport;

    expect($data->require('t', ['id', 'x'], $report))->toBeTrue()
        ->and($data->rows('t'))->toBe([['id' => '1', 'x' => "a\nb"], ['id' => '2', 'x' => 'c']]);
});

it('reports a short row on its line in a file ended by carriage returns', function () {
    $data = new OldBmsData(obdFolder(['t' => "id,x\r1,2\r3\r"]));
    $report = new ImportReport;
    $data->require('t', ['id', 'x'], $report);

    expect(implode(' ', $report->problems()))->toContain('line 3');
});

it('reads a header after a byte order mark, quoted or not', function () {
    foreach (["\xEF\xBB\xBF\"id\",\"x\"\n1,2\n", "\xEF\xBB\xBFid,x\n1,2\n"] as $csv) {
        $data = new OldBmsData(obdFolder(['t' => $csv]));
        $report = new ImportReport;

        expect($data->require('t', ['id', 'x'], $report))->toBeTrue()
            ->and($data->rows('t'))->toBe([['id' => '1', 'x' => '2']]);
    }
});

it('reports a row with too few or too many fields by file and line', function () {
    $report = new ImportReport;
    $ok = (new OldBmsData(obdFolder(['t' => "id,a,b\n1,2,3\n2,3\n3,4,5,6\n"])))->require('t', ['id'], $report);

    expect($ok)->toBeFalse()->and($report->problems())->toBe([
        't line 3 has 2 fields, expected 3',
        't line 4 has 4 fields, expected 3',
    ]);
});

it('keeps a stray quote inside an unquoted value in its own row', function () {
    $report = new ImportReport;
    $data = new OldBmsData(obdFolder(['t' => "id,a\n1,12\" pipe\n2,x\n3,y\n"]));
    $ok = $data->require('t', ['id'], $report);

    expect($ok)->toBeTrue()->and($report->hasProblems())->toBeFalse()
        ->and($data->rows('t'))->toHaveCount(3);
});

it('reports a quote that is never closed', function () {
    $report = new ImportReport;
    $ok = (new OldBmsData(obdFolder(['t' => "id,a\n1,\"open\n2,x\n"])))->require('t', ['id'], $report);

    expect($ok)->toBeFalse()->and($report->problems()[0])->toContain('t line 2');
});

it('reports an empty file', function () {
    $report = new ImportReport;
    $ok = (new OldBmsData(obdFolder(['t' => ''])))->require('t', ['id'], $report);

    expect($ok)->toBeFalse()->and($report->problems())->toBe(['t is empty.']);
});
