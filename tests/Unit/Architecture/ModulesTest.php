<?php

/*
 * Architecture: which module may use which (#133).
 *
 * Modules sit in layers. A module uses the modules below it and never one above it, so Core can be
 * read, tested and changed without the others, and a new module does not drag the old ones along.
 * Production code is everything under modules/<Name>/ but its tests. A module's tests keep to the same
 * layers (#142), so Core's suite runs without Register and Work hours: a test that needs a module above
 * lives in that module's suite, and one that sweeps the whole application (every changing route, every
 * audited column) lives in tests/.
 *
 * Where today's code already breaks a rule, the exception is listed below with the issue that removes
 * it. A list only shrinks: a new break fails the test, and so does an entry that no longer breaks
 * anything (take it off the list).
 */

use Tests\Support\SourceScan;

/** Each module and the modules it may use. A new module must be added here before its code passes. */
const MODULE_LAYERS = [
    'Core' => [],
    'Register' => ['Core'],
    'WorkHours' => ['Core', 'Register'],
];

/**
 * Uses that break the layers today, as "file -> class".
 */
const LAYER_EXCEPTIONS = [];

/** Uses of another module's controllers and middleware, as "file -> class". */
const HTTP_EXCEPTIONS = [];

/**
 * Register's models another module may name: Group alone, as the target of a relation (a project belongs to a
 * group). Everything else is read through Modules\Register\Api (RegisterReader, Groups), so Register's rules are
 * stated once (#132). Seeders and factories build made-up data across modules and are left out.
 */
const REGISTER_MODELS_OPEN = ['Modules\Register\Models\Group'];

/** Other modules' uses of Register's models today, as "file -> class". */
const REGISTER_MODEL_EXCEPTIONS = [];

/** @return list<array{file: string, module: string, line: int, name: string, target: string}> */
function crossModuleNames(): array
{
    $out = [];
    foreach (SourceScan::moduleCode() as $file) {
        $module = SourceScan::module($file);
        foreach (SourceScan::moduleNames($file) as $use) {
            $target = explode('\\', $use['name'])[1] ?? '';
            if ($target !== '' && $target !== $module) {
                $out[] = ['file' => $file, 'module' => $module, ...$use, 'target' => $target];
            }
        }
    }

    return $out;
}

it('knows the layer of every module', function () {
    $modules = array_map('basename', glob(SourceScan::root().'/modules/*', GLOB_ONLYDIR) ?: []);
    sort($modules);
    $known = array_keys(MODULE_LAYERS);
    sort($known);

    expect($modules)->toBe($known, 'Add the new module to MODULE_LAYERS with the modules it may use.');
});

it('keeps every module to the modules below it', function () {
    $found = [];
    foreach (crossModuleNames() as $use) {
        if (! in_array($use['target'], MODULE_LAYERS[$use['module']] ?? [], true) && ! str_contains($use['name'], '\\tests\\')) {
            $found[] = "{$use['file']} -> {$use['name']}";
        }
    }

    SourceScan::expectOnlyKnown($found, LAYER_EXCEPTIONS, 'A module uses a module it may not (see MODULE_LAYERS)');
});

it('keeps each module\'s controllers and middleware to itself', function () {
    $found = [];
    foreach (crossModuleNames() as $use) {
        if (str_starts_with($use['name'], "Modules\\{$use['target']}\\Http\\")) {
            $found[] = "{$use['file']} -> {$use['name']}";
        }
    }

    SourceScan::expectOnlyKnown($found, HTTP_EXCEPTIONS, 'A module uses another module\'s Http classes');
});

it('reads Register through its Api, not its models', function () {
    $found = [];
    foreach (crossModuleNames() as $use) {
        if (str_starts_with($use['name'], 'Modules\\Register\\Models\\') && ! in_array($use['name'], REGISTER_MODELS_OPEN, true)
            && ! str_contains($use['file'], '/Seeders/') && ! str_contains($use['file'], '/database/factories/')) {
            $found[] = "{$use['file']} -> {$use['name']}";
        }
    }

    SourceScan::expectOnlyKnown($found, REGISTER_MODEL_EXCEPTIONS, 'Read Register through Modules\\Register\\Api');
});

it('never uses test code from production code', function () {
    $found = [];
    foreach (SourceScan::moduleCode() as $file) {
        foreach (SourceScan::moduleNames($file) as $use) {
            if (preg_match('/\\\\tests\\\\/', $use['name']) === 1) {
                $found[] = "{$file}:{$use['line']} -> {$use['name']}";
            }
        }
    }

    expect($found)->toBe([]);
});

/**
 * Classes in tests/Support that belong to a module though they name none of its classes: WorkHoursRulesFixture
 * saves the work-hours rules, which only Work hours reads.
 */
const SUPPORT_OWNERS = ['Tests\Support\WorkHoursRulesFixture' => 'WorkHours'];

it('keeps each module\'s tests to its own module and the modules below it', function () {
    $testFiles = array_values(array_filter(SourceScan::files(['tests', 'modules']), fn (string $f) => SourceScan::isTest($f) && ! SourceScan::isBlade($f)));

    // Every global helper, with the module whose tests declare it ('' for the application's own tests).
    $helperModule = [];
    foreach ($testFiles as $file) {
        foreach (SourceScan::globals($file) as $global) {
            if ($global['kind'] === 'function') {
                $helperModule[$global['name']] = SourceScan::module($file) ?? '';
            }
        }
    }

    // The modules each class in tests/Support needs.
    $supportModules = [];
    foreach (SourceScan::files(['tests/Support']) as $file) {
        $class = 'Tests\\Support\\'.basename($file, '.php');
        $names = array_map(fn (array $use) => explode('\\', $use['name'])[1] ?? '', SourceScan::moduleNames($file));
        $supportModules[$class] = array_values(array_unique([...$names, ...(isset(SUPPORT_OWNERS[$class]) ? [SUPPORT_OWNERS[$class]] : [])]));
    }

    $found = [];
    foreach ($testFiles as $file) {
        $module = SourceScan::module($file);
        if ($module === null) {
            continue;
        }
        $allowed = [$module, ...(MODULE_LAYERS[$module] ?? [])];
        foreach (SourceScan::moduleNames($file) as $use) {
            if (! in_array(explode('\\', $use['name'])[1] ?? '', $allowed, true)) {
                $found[] = "{$file}:{$use['line']} -> {$use['name']}";
            }
        }
        foreach (SourceScan::qualifiedNames($file, 'Tests') as $use) {
            foreach (array_diff($supportModules[$use['name']] ?? [], $allowed) as $above) {
                $found[] = "{$file}:{$use['line']} -> {$use['name']} ({$above})";
            }
        }
        foreach (SourceScan::functionCalls($file) as $call) {
            $owner = $helperModule[$call['name']] ?? null;
            if ($owner !== null && ! in_array($owner, $allowed, true)) {
                $found[] = "{$file}:{$call['line']} -> {$call['name']}() of ".($owner === '' ? 'tests/' : $owner);
            }
        }
    }

    expect($found)->toBe([], "A module's test uses a module above it. Move the test to that module's suite, or to tests/ if it sweeps the whole application.");
});

it('sees a module test that uses a module above it', function () {
    // Guards the scan itself: Work hours' tests name Register and Core, so the scan finds those names.
    $names = array_column(SourceScan::moduleNames('modules/WorkHours/tests/Feature/CurrencyChoiceTest.php'), 'name');
    $calls = array_column(SourceScan::functionCalls('modules/WorkHours/tests/Feature/CurrencyChoiceTest.php'), 'name');

    expect($names)->toContain('Modules\Register\Models\LotOwner')
        ->and($calls)->toContain('ccCurrencyOwner')
        ->and(array_column(SourceScan::qualifiedNames('modules/WorkHours/tests/Feature/CurrencyChoiceTest.php', 'Tests'), 'name'))->toContain('Tests\Support\LockOrder');
});

arch('Core never uses Work hours')
    ->expect('Modules\Core')
    ->not->toUse('Modules\WorkHours');

arch('Core never uses Register')
    ->expect('Modules\Core')
    ->not->toUse('Modules\Register');

/*
 * The shared files name no module but Core (#134, #135). A module adds its menu entries, middleware, nightly
 * jobs and stop pages from its own service provider; bootstrap/providers.php alone lists the providers.
 */
it('keeps bootstrap/app.php and the app routes free of module classes', function () {
    $found = [];
    foreach (['bootstrap/app.php', ...SourceScan::files(['routes'])] as $file) {
        $found = [...$found, ...SourceScan::grep($file, '/Modules\\\\/', keepStrings: true)];
    }

    expect($found)->toBe([], 'Register the module\'s middleware, schedule and exceptions from its service provider.');
});

it('keeps the app\'s own code and views to Core', function () {
    $found = [];
    foreach (SourceScan::files(['app', 'resources/views']) as $file) {
        $found = [...$found, ...SourceScan::grep($file, '/Modules\\\\(?!Core\\\\)\w+/', keepStrings: true)];
    }

    expect($found)->toBe([], 'The layout and the app name no module but Core: use the Menu, PageSlots or StopPages registries.');
});

it('runs no model query in the shared views', function () {
    $found = [];
    foreach (SourceScan::files(['resources/views']) as $file) {
        $found = [...$found, ...SourceScan::grep($file, '/::query\s*\(/', keepStrings: true)];
    }

    expect($found)->toBe([], 'A menu badge is a count closure on its MenuItem, added by the module that owns it.');
});

it('keeps queries, controllers\' constants and label tables out of the modules\' views', function () {
    $found = [];
    foreach (SourceScan::files(['modules/*/resources/views', 'resources/views']) as $file) {
        $found = [...$found, ...SourceScan::grep($file, '/::(?:query|current)\s*\(|Http\\\\Controllers\\\\|::ROLES\b/', keepStrings: true)];
    }

    expect($found)->toBe([], 'Read in the controller, a presenter (LotPage, VersionPage) or a view composer, and use label() methods (#220).');
});
