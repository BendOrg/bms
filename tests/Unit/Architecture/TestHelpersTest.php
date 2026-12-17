<?php

/*
 * Architecture: the global helpers of the test files (#247).
 *
 * A Pest file declares its helpers as plain functions, so they are global. Two files that declare the same
 * name cannot be loaded into one process, and under `pest --parallel` they clash only when both land in the
 * same worker, so the failure comes and goes. These tests make the convention in tests/Pest.php a checked
 * rule: every file's helpers carry one prefix of the file's own, and no name is declared twice.
 *
 * A helper that more than one file needs is a static method of a class in tests/Support (Tests\Support),
 * never a function.
 */

use Tests\Support\SourceScan;

/** @return array<string, list<array{kind: string, name: string, line: int}>> file => its globals */
$globalsByFile = function (): array {
    $out = [];
    foreach (SourceScan::files(['tests', 'modules']) as $file) {
        if (SourceScan::isTest($file) && ! SourceScan::isBlade($file)) {
            $globals = SourceScan::globals($file);
            if ($globals !== []) {
                $out[$file] = $globals;
            }
        }
    }

    return $out;
};

/** The prefix of a helper's name: its first word, the lower-case letters before a capital or "_". */
$prefixOf = fn (string $name): ?string => preg_match('/^([a-z][a-z0-9]*)(?=[A-Z_])/', $name, $m) === 1 ? $m[1] : null;

it('declares every global function and constant in one test file only', function () use ($globalsByFile) {
    $seen = [];
    foreach ($globalsByFile() as $file => $globals) {
        foreach ($globals as $global) {
            $seen[strtolower($global['kind'].' '.$global['name'])][] = "{$file}:{$global['line']}";
        }
    }
    $twice = array_filter($seen, fn (array $places) => count($places) > 1);

    expect($twice)->toBe([], 'Two test files declare the same global name, a fatal error when both load. Rename one, or make the helper a class in tests/Support.');
});

it('gives the helpers of each test file one prefix, and no two files the same prefix', function () use ($globalsByFile, $prefixOf) {
    $problems = [];
    $owners = [];
    foreach ($globalsByFile() as $file => $globals) {
        $functions = array_values(array_filter($globals, fn (array $g) => $g['kind'] === 'function'));
        if ($functions === []) {
            continue;
        }
        $prefixes = array_values(array_unique(array_map(fn (array $g) => $prefixOf($g['name']) ?? '', $functions)));
        if (count($prefixes) !== 1 || $prefixes[0] === '') {
            $problems[] = "{$file}: ".implode(', ', array_map(fn (array $g) => $g['name'], $functions));

            continue;
        }
        $owners[$prefixes[0]][] = $file;
    }
    foreach ($owners as $prefix => $files) {
        if (count($files) > 1) {
            $problems[] = "prefix {$prefix}: ".implode(', ', $files);
        }
    }

    expect($problems)->toBe([], 'Name every helper of a test file with one prefix (fooScene, fooUser) that no other test file uses.');
});

it('finds the helpers it checks', function () use ($globalsByFile) {
    // Guards the scan itself: a change to SourceScan that finds nothing would pass the tests above.
    $names = array_merge(...array_map(fn (array $g) => array_column($g, 'name'), array_values($globalsByFile())));

    expect($names)->toContain('crhLink', 'MODULE_LAYERS')
        ->and(count($names))->toBeGreaterThan(200);
});
