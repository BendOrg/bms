<?php

/*
 * Released migrations are frozen (#242). Production has run every migration in
 * tests/Support/released-migrations.sha256 and never runs it again, so a change to one would reach
 * the tests but never the live database. Change the schema with a new migration instead, and append
 * its line to the list in the pull request that adds it (CONTRIBUTING.md, #338).
 */

/** @return array<string, string> path => SHA-256 */
function mtReleasedMigrations(): array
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

/**
 * Released migrations a ruling removed: still listed above, as the list only grows, but their files are gone.
 *
 * @return array<string, string> path => issue
 */
function mtRetiredMigrations(): array
{
    $retired = [];
    foreach (file(dirname(__DIR__, 3).'/tests/Support/retired-migrations.txt', FILE_IGNORE_NEW_LINES) as $line) {
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        expect(preg_match('/^(\S+\.php)  (#\d+)$/', $line, $m))->toBe(1, "retired-migrations.txt: \"{$line}\" is not \"<path>  #<issue>\"");
        $retired[$m[1]] = $m[2];
    }

    return $retired;
}

/**
 * Released migrations a ruling changed in place (#363): in the pull request that lists one here, its line in
 * released-migrations.sha256 may carry a new hash, or sit in name order rather than at the end
 * (scripts/check-migration-list.sh compares with the base's copy, so the exception ends with that pull request,
 * #364). Nothing else is relaxed: the hash check below applies to them as to every released migration.
 *
 * @return array<string, string> path => issue
 */
function mtRebaselinedMigrations(): array
{
    $rebaselined = [];
    foreach (file(dirname(__DIR__, 3).'/tests/Support/rebaselined-migrations.txt', FILE_IGNORE_NEW_LINES) as $line) {
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        expect(preg_match('/^(\S+\.php)  (#\d+)$/', $line, $m))->toBe(1, "rebaselined-migrations.txt: \"{$line}\" is not \"<path>  #<issue>\"");
        $rebaselined[$m[1]] = $m[2];
    }

    return $rebaselined;
}

it('lists the released migrations', function () {
    expect(mtReleasedMigrations())->toHaveKey('modules/Core/database/migrations/2026_12_16_000120_create_audit_tables.php');
});

it('retires only listed migrations whose files are gone (#323)', function () {
    foreach (mtRetiredMigrations() as $path => $issue) {
        expect(array_key_exists($path, mtReleasedMigrations()))->toBeTrue("Retired {$path} ({$issue}) is not in released-migrations.sha256.")
            ->and(is_file(dirname(__DIR__, 3).'/'.$path))->toBeFalse("Retired {$path} ({$issue}) still exists.");
    }
});

it('rebaselines only released migrations whose files are there (#363)', function () {
    foreach (mtRebaselinedMigrations() as $path => $issue) {
        expect(array_key_exists($path, mtReleasedMigrations()))->toBeTrue("Rebaselined {$path} ({$issue}) is not in released-migrations.sha256.")
            ->and(array_key_exists($path, mtRetiredMigrations()))->toBeFalse("Rebaselined {$path} ({$issue}) is retired.")
            ->and(is_file(dirname(__DIR__, 3).'/'.$path))->toBeTrue("Rebaselined {$path} ({$issue}) is gone.");
    }
});

it('never changes, moves or removes a released migration', function () {
    foreach (array_diff_key(mtReleasedMigrations(), mtRetiredMigrations()) as $path => $hash) {
        expect(is_file(dirname(__DIR__, 3).'/'.$path))->toBeTrue("Released migration {$path} is gone. Released migrations are never moved or removed.");
        expect(hash_file('sha256', dirname(__DIR__, 3).'/'.$path))->toBe($hash, "Released migration {$path} was changed. Put the change in a new migration instead.");
    }
});

it('lists every migration, so none can reach develop and staging without being frozen (#338)', function () {
    $root = dirname(__DIR__, 3);
    $files = [...glob($root.'/database/migrations/*.php') ?: [], ...glob($root.'/modules/*/database/migrations/*.php') ?: []];
    $unlisted = array_values(array_diff(
        array_map(fn (string $file) => substr($file, strlen($root) + 1), $files),
        array_keys(mtReleasedMigrations()),
    ));

    expect($unlisted)->toBe([], "Append these to tests/Support/released-migrations.sha256 (CONTRIBUTING.md): \n".implode("\n", $unlisted));
});

it('lists only migrations that sort after every earlier entry, so an older one is never slipped in', function () {
    $names = array_map('basename', array_keys(mtReleasedMigrations()));
    $sorted = $names;
    sort($sorted, SORT_STRING);

    expect($names)->toBe($sorted);
});

/*
 * Migration order (#138). Laravel runs every module's migrations in one list sorted by file name, so the
 * timestamp at the front of the name is the order. CLAUDE.md, "Migrations", gives the rule; these check what
 * can be checked.
 */

/** @return array<string, string> every migration file (path from the project root), by path, sorted by name */
function mtAllMigrations(): array
{
    $root = dirname(__DIR__, 3);
    $out = [];
    foreach ([...glob($root.'/database/migrations/*.php') ?: [], ...glob($root.'/modules/*/database/migrations/*.php') ?: []] as $file) {
        $out[substr($file, strlen($root) + 1)] = basename($file);
    }
    asort($out, SORT_STRING);

    return $out;
}

function mtMigrationStamp(string $path): string
{
    return substr(basename($path), 0, 17);
}

it('names every migration with a make:migration timestamp, and no two share one', function () {
    $stamps = [];
    foreach (mtAllMigrations() as $path => $name) {
        expect(preg_match('/^\d{4}_\d{2}_\d{2}_\d{6}_[a-z0-9_]+\.php$/', $name))->toBe(1, "{$path}: a migration's name is its make:migration timestamp and a snake_case description.");
        $stamps[mtMigrationStamp($path)][] = $path;
    }
    $shared = array_filter($stamps, fn (array $paths) => count($paths) > 1);

    expect($shared)->toBe([], 'Migrations that share a timestamp run in an order set by their names. Give each its own (sail artisan make:migration).');
});

it('puts every new migration after the newest released one', function () {
    $released = array_keys(mtReleasedMigrations());
    $newest = max(array_map('mtMigrationStamp', $released));
    $early = [];
    foreach (array_keys(mtAllMigrations()) as $path) {
        if (! in_array($path, $released, true) && mtMigrationStamp($path) <= $newest) {
            $early[] = $path;
        }
    }

    expect($early)->toBe([], "These unreleased migrations sort before the newest released one ({$newest}), so a fresh database and production would run them in different orders. Make them again with sail artisan make:migration.");
});

it('creates a table before any migration points a foreign key at it', function () {
    $createdIn = [];
    foreach (array_keys(mtAllMigrations()) as $path) {
        preg_match_all("/Schema::create\(\s*'([a-z0-9_]+)'/", (string) file_get_contents(dirname(__DIR__, 3).'/'.$path), $m);
        foreach ($m[1] as $table) {
            $createdIn[$table] ??= $path;
        }
    }

    $wrong = [];
    foreach (array_keys(mtAllMigrations()) as $path) {
        $source = (string) file_get_contents(dirname(__DIR__, 3).'/'.$path);
        if (preg_match('/->constrained\(\s*\)/', $source) === 1) {
            $wrong[] = "{$path}: constrained() without a table; name the table so the order can be checked";
        }
        preg_match_all("/(?:->constrained|->on)\(\s*'([a-z0-9_]+)'/", $source, $m);
        foreach (array_unique($m[1]) as $table) {
            $target = $createdIn[$table] ?? null;
            if ($target === null) {
                $wrong[] = "{$path} -> {$table}: no migration creates it";
            } elseif ($target !== $path && mtMigrationStamp($target) >= mtMigrationStamp($path)) {
                $wrong[] = "{$path} -> {$table}: created later, in {$target}";
            }
        }
    }

    expect($wrong)->toBe([], 'A foreign key must sort after the migration that creates its table, by timestamp, not by name.');
});

it('creates the groups tables only in the Groups module\'s baseline (#364)', function () {
    $creators = [];
    foreach (array_keys(mtAllMigrations()) as $path) {
        if (preg_match_all("/Schema::create\\(\\s*'(groups|group_memberships|group_roles)'/", (string) file_get_contents(dirname(__DIR__, 3).'/'.$path), $m)) {
            foreach ($m[1] as $table) {
                $creators[$table][] = $path;
            }
        }
    }
    expect($creators)->toBe([
        'groups' => ['modules/Groups/database/migrations/2026_12_16_000160_create_groups_tables.php'],
        'group_memberships' => ['modules/Groups/database/migrations/2026_12_16_000160_create_groups_tables.php'],
        'group_roles' => ['modules/Groups/database/migrations/2026_12_16_000160_create_groups_tables.php'],
    ]);
});

/**
 * The application's classes a migration may use. AddSettingToVersions is written to be run by a migration:
 * it passes over a key that is no longer defined, so an old migration still runs on a fresh database.
 */
const MIGRATION_CLASSES_OPEN = ['Modules\\Core\\Policies\\AddSettingToVersions'];

it('builds the schema with the schema and query builders, never with the application\'s classes', function () {
    $found = [];
    foreach (array_keys(mtAllMigrations()) as $path) {
        foreach (token_get_all((string) file_get_contents(dirname(__DIR__, 3).'/'.$path)) as $token) {
            if (is_array($token) && in_array($token[0], [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)
                && preg_match('/^\\\\?(Modules|App)\\\\|Eloquent\\\\Model$/', $token[1]) === 1
                && ! in_array(ltrim($token[1], '\\'), MIGRATION_CLASSES_OPEN, true)) {
                $found[] = "{$path}:{$token[2]} -> {$token[1]}";
            }
        }
    }

    expect($found)->toBe([], 'A migration that uses a model or a module service breaks when that class changes later. Use Schema:: and DB::table() with the values written out; a new setting goes into the versions with AddSettingToVersions.');
});
