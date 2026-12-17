<?php

/*
 * Architecture: service location (#147).
 *
 * A class takes what it needs in its constructor (a controller, a command, a service), so its needs are
 * visible and a test can hand it something else. app(...) is left where there is no constructor to use:
 * models, static methods, closures in service providers and gates, seeders, the global helpers, and the
 * application's own environment checks (app()->isProduction()).
 *
 * This is a ratchet: the count may only fall. When it falls, lower APP_CALLS to the new count.
 */

use Tests\Support\SourceScan;

/**
 * The app(...) calls in the production code on 17 December 2026, after the constructors took over, plus one
 * for each migration that brings a setting into the existing versions with AddSettingToVersions: a migration
 * has no constructor to take it in (#180, #202).
 */
const APP_CALLS = 68;

it('does not add app() calls to the production code', function () {
    $files = array_values(array_filter(
        SourceScan::files(['app', 'modules', 'config', 'database', 'routes', 'bootstrap']),
        fn (string $f) => ! SourceScan::isTest($f) && ! SourceScan::isBlade($f) && ! str_starts_with($f, 'bootstrap/cache/'),
    ));
    $found = [];
    foreach ($files as $file) {
        $found = [...$found, ...SourceScan::grepAll($file, '/(?<![\w$>:\\\\])app\s*\(/')];
    }

    expect(count($found))->toBeLessThanOrEqual(APP_CALLS, "New app() calls. Take the class in the constructor instead:\n".implode("\n", $found))
        ->and(count($found))->toBe(APP_CALLS, 'Fewer app() calls than APP_CALLS: lower it to '.count($found).'.');
});
