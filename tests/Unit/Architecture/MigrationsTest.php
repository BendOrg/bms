<?php

/*
 * Released migrations are frozen (#242). Production has run every migration in
 * tests/Support/released-migrations.sha256 and never runs it again, so a change to one would reach
 * the tests but never the live database. Change the schema with a new migration instead, and append
 * its line to the list when it is released (CONTRIBUTING.md).
 */

/** @return array<string, string> path => SHA-256 */
function releasedMigrations(): array
{
    $list = [];
    foreach (file(dirname(__DIR__, 3).'/tests/Support/released-migrations.sha256', FILE_IGNORE_NEW_LINES) as $n => $line) {
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        expect(preg_match('/^([0-9a-f]{64})  (\S+\.php)$/', $line, $m))->toBe(1, 'Line '.($n + 1).' of released-migrations.sha256 is not "<sha256>  <path>"');
        expect($list)->not->toHaveKey($m[2], "{$m[2]} is listed twice");
        $list[$m[2]] = $m[1];
    }

    return $list;
}

it('lists the released migrations', function () {
    expect(releasedMigrations())->toHaveKey('modules/Core/database/migrations/2026_12_16_000100_take_over_older_schema.php');
});

it('never changes, moves or removes a released migration', function () {
    foreach (releasedMigrations() as $path => $hash) {
        expect(is_file(dirname(__DIR__, 3).'/'.$path))->toBeTrue("Released migration {$path} is gone. Released migrations are never moved or removed.");
        expect(hash_file('sha256', dirname(__DIR__, 3).'/'.$path))->toBe($hash, "Released migration {$path} was changed. Put the change in a new migration instead.");
    }
});

it('lists only migrations that sort after every earlier entry, so an older one is never slipped in', function () {
    $names = array_map('basename', array_keys(releasedMigrations()));
    $sorted = $names;
    sort($sorted, SORT_STRING);

    expect($names)->toBe($sorted);
});
