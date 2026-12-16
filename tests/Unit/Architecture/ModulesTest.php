<?php

/*
 * Architecture: which module may use which (#133).
 *
 * Modules sit in layers. A module uses the modules below it and never one above it, so Core can be
 * read, tested and changed without the others, and a new module does not drag the old ones along.
 * Production code is everything under modules/<Name>/ but its tests; the tests may reach across, as
 * the sweeps (every changing route, every audited column) must.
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
const LAYER_EXCEPTIONS = [
    // #131: Contact asks Register for carers and group memberships; the factory makes carer links.
    'modules/Core/Models/Contact.php -> Modules\Register\Models\CarerLink',
    'modules/Core/Models/Contact.php -> Modules\Register\Models\GroupMembership',
    'modules/Core/database/factories/ContactFactory.php -> Modules\Register\Models\CarerLink',
    // #130: the lot page shows work-hours facts by calling Work hours directly.
    'modules/Register/Http/Controllers/LotController.php -> Modules\WorkHours\Obligations\NoPeriodBefore',
    'modules/Register/Http/Controllers/LotController.php -> Modules\WorkHours\Obligations\PeriodCalendar',
    'modules/Register/Http/Controllers/LotController.php -> Modules\WorkHours\Reports\HouseholdHours',
];

/** Uses of another module's controllers and middleware, as "file -> class". */
const HTTP_EXCEPTIONS = [
    // #131: the contact page asks Core's removal controller for its panel; it belongs in Core\Privacy.
    'modules/Register/Http/Controllers/ContactController.php -> Modules\Core\Http\Controllers\RemovalController',
];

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

arch('Core never uses Work hours')
    ->expect('Modules\Core')
    ->not->toUse('Modules\WorkHours');
