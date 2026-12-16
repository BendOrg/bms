<?php

/**
 * Every module's migrations are run in the order of their file names (#138). The baseline of #174 gives
 * each module a block (Core 2026_12_16_0001xx, Register 0002xx, Work hours 0003xx); later migrations use
 * real make:migration timestamps.
 */
function migrationNames(): array
{
    $names = [];
    foreach ([database_path('migrations'), ...app('migrator')->paths()] as $path) {
        foreach (glob($path.'/*.php') ?: [] as $file) {
            $names[] = basename($file, '.php');
        }
    }
    sort($names);

    return $names;
}

it('gives every migration a timestamp of its own', function () {
    $prefixes = array_map(fn (string $n) => substr($n, 0, 17), migrationNames());

    expect(array_values(array_unique(array_diff_assoc($prefixes, array_unique($prefixes)))))->toBe([]);
});

it('takes over an older schema before any table of a module is made', function () {
    $modules = array_values(array_filter(migrationNames(), fn (string $n) => ! str_starts_with($n, '0001_01_01_')));

    expect($modules[0])->toBe('2026_12_16_000100_take_over_older_schema');
});
