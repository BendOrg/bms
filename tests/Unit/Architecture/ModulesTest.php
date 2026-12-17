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

use Illuminate\Support\Str;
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
 * Register's classes another module may name outside Modules\Register\Api: Group alone, as the target of a relation (a
 * project belongs to a group) and as what Groups hands out; it is never queried outside Register (see the test on
 * Group:: below). Everything else is read through Modules\Register\Api (RegisterReader, Groups and the checks other
 * modules add to), so Register's rules are stated once (#132). Seeders and factories build made-up data across
 * modules and are left out.
 */
const REGISTER_OPEN = ['Modules\Register\Models\Group'];

/** Other modules' uses of Register outside its Api today, as "file -> class". */
const REGISTER_EXCEPTIONS = [
    // #132: the move-in checks move into Register's Api, and the move-in slot hands over the day.
    'modules/WorkHours/Http/Controllers/RoleHelpController.php -> Modules\\Register\\Occupancy\\Moves',
    'modules/WorkHours/Register/RegisterPages.php -> Modules\\Register\\Occupancy\\MoveInChecks',
    'modules/WorkHours/Register/RegisterPages.php -> Modules\\Register\\Occupancy\\Moves',
    'modules/WorkHours/WorkHoursServiceProvider.php -> Modules\\Register\\Occupancy\\MoveInChecks',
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

/**
 * Each module folder's key (view namespace, `module:` middleware) and code (route names, setting keys), read from its
 * provider, so a string can be traced to the module it names.
 *
 * @return array<string, array{key: string, code: string}>
 */
function moduleKeys(): array
{
    $out = [];
    foreach (array_keys(MODULE_LAYERS) as $folder) {
        $provider = SourceScan::read("modules/{$folder}/{$folder}ServiceProvider.php");
        $key = strtolower($folder);
        $out[$folder] = ['key' => $key, 'code' => preg_match("/\bcode:\s*'([a-z]+)'/", $provider, $m) === 1 ? $m[1] : $key];
    }

    return $out;
}

/** @return array<string, string> each table a module's model keeps its rows in, and that module's folder */
function tableOwners(): array
{
    $out = [];
    foreach (SourceScan::files(['modules/*/Models']) as $file) {
        $code = SourceScan::read($file);
        if (preg_match('/^(?:final\s+|abstract\s+)?class\s+(\w+)/m', $code, $class) !== 1 || str_contains($code, 'abstract class')) {
            continue;
        }
        $table = preg_match("/protected\s+\\\$table\s*=\s*'([a-z0-9_]+)'/", $code, $m) === 1 ? $m[1] : Str::snake(Str::pluralStudly($class[1]));
        $out[$table] = (string) SourceScan::module($file);
    }

    return $out;
}

/**
 * The module a string in a module's code names, or null: a view or component (`workhours::`), a route name or
 * setting key (`wh.`, `register.`), the `module:<key>` switch, a validation rule on a table (`exists:lots,id`),
 * or a table another module's model keeps (#339). A one-word table (lots, groups) counts only in a validation
 * rule or as the first argument of a table call (tableArguments), as the word alone is too common.
 */
function moduleNamedBy(string $text, bool $isTableArgument = false): ?string
{
    static $byKey = null, $byCode = null, $tables = null;
    if ($byKey === null) {
        $byKey = $byCode = [];
        foreach (moduleKeys() as $folder => $names) {
            $byKey[$names['key']] = $folder;
            $byCode[$names['code']] = $folder;
        }
        $tables = tableOwners();
    }

    return match (true) {
        preg_match('/^([a-z]+)::/', $text, $m) === 1 => $byKey[$m[1]] ?? null,
        preg_match('/^module:([a-z]+)$/', $text, $m) === 1 => $byKey[$m[1]] ?? null,
        preg_match('/^([a-z]+)\.[a-z0-9_-]/', $text, $m) === 1 => $byCode[$m[1]] ?? null,
        preg_match('/^(?:exists|unique):([a-z0-9_]+)/', $text, $m) === 1 => $tables[$m[1]] ?? null,
        $isTableArgument || str_contains($text, '_') => $tables[$text] ?? null,
        default => null,
    };
}

/**
 * The tables a file passes to a table call: DB::table('x'), ->from('x'), joins, Rule::exists/unique('x') and
 * ContactReference('x', ...).
 *
 * @return list<string>
 */
function tableArguments(string $file): array
{
    preg_match_all("/\b(?:table|from|join|leftJoin|rightJoin|exists|unique|ContactReference)\(\s*'([a-z0-9_]+)'/", SourceScan::code($file, keepStrings: true), $m);

    return $m[1];
}

/**
 * Names in strings that break the layers today, as "file -> text". Migrations are left out: they are frozen once
 * released, and Core's take-over migration builds every older table.
 */
const STRING_NAME_EXCEPTIONS = [
    // #131: Core names Register's pages for a person.
    'modules/Core/Http/Controllers/LoginEmailController.php -> register.me',
    'modules/Core/Http/Controllers/TwoStepSetupController.php -> register.me',
    'modules/Core/resources/views/access-groups/show.blade.php -> register.contacts.show',
    'modules/Core/resources/views/me/email-confirm.blade.php -> register.me',
    'modules/Core/resources/views/me/email.blade.php -> register.me',
    'modules/Core/resources/views/removals/index.blade.php -> register.contacts.show',
    'modules/Core/resources/views/two-step/_status.blade.php -> register.contacts.two-step.reset',
    'modules/Core/resources/views/two-step/codes.blade.php -> register.me',
    'modules/Core/resources/views/two-step/setup.blade.php -> register.me',
    // #130: Work hours' table and route named by Register.
    'modules/Register/Privacy/RegisterPersonalData.php -> currency_choices',
    'modules/Register/resources/views/occupancies/move-in.blade.php -> wh.role-help',
];

it('names no route, view, setting or table of a module above it in a string', function () {
    $found = [];
    foreach (SourceScan::moduleCode() as $file) {
        if (SourceScan::isMigration($file)) {
            continue;
        }
        $module = (string) SourceScan::module($file);
        $named = [
            ...array_map(fn (array $s) => [$s['text'], false], SourceScan::strings($file)),
            ...array_map(fn (string $t) => [$t, true], tableArguments($file)),
        ];
        foreach ($named as [$text, $isTable]) {
            $target = moduleNamedBy($text, $isTable);
            if ($target !== null && $target !== $module && ! in_array($target, MODULE_LAYERS[$module] ?? [], true)) {
                $found[] = "{$file} -> {$text}";
            }
        }
    }

    SourceScan::expectOnlyKnown($found, STRING_NAME_EXCEPTIONS, 'A module names a route, view, setting or table of a module above it (see MODULE_LAYERS)');
});

it('reads class names in strings and grouped imports as uses (#339)', function () {
    $file = 'storage/framework/scan-sample-'.getmypid().'.php';
    file_put_contents(SourceScan::root().'/'.$file, <<<'PHP'
        <?php
        use Modules\{WorkHours\Models\Entry, Core\Models\Contact as C};
        use Modules\Register\{Api\Groups, Models\Group};
        $x = app('Modules\WorkHours\Tasks\TaskNotifier');
        $y = "Modules\\WorkHours\\Board\\BoardJobs";
        $z = route('wh.periods.show');
        PHP);
    try {
        expect(array_column(SourceScan::moduleNames($file), 'name'))->toBe([
            'Modules\WorkHours\Models\Entry', 'Modules\Core\Models\Contact',
            'Modules\Register\Api\Groups', 'Modules\Register\Models\Group',
            'Modules\WorkHours\Tasks\TaskNotifier', 'Modules\WorkHours\Board\BoardJobs',
        ])->and(moduleNamedBy('wh.periods.show'))->toBe('WorkHours')
            ->and(moduleNamedBy('workhours::register.role-help'))->toBe('WorkHours')
            ->and(moduleNamedBy('register.me'))->toBe('Register')
            ->and(moduleNamedBy('wh_entries'))->toBe('WorkHours')
            ->and(moduleNamedBy('lots'))->toBeNull()
            ->and(moduleNamedBy('lots', isTableArgument: true))->toBe('Register')
            ->and(moduleNamedBy('exists:lots,id'))->toBe('Register')
            ->and(moduleNamedBy('app.timezone'))->toBeNull();
    } finally {
        @unlink(SourceScan::root().'/'.$file);
    }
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

it('reads Register through its Api, not its models or services', function () {
    $found = [];
    foreach (crossModuleNames() as $use) {
        if (str_starts_with($use['name'], 'Modules\\Register\\') && ! str_starts_with($use['name'], 'Modules\\Register\\Api\\')
            && ! in_array($use['name'], REGISTER_OPEN, true)
            && ! str_contains($use['file'], '/Seeders/') && ! str_contains($use['file'], '/database/factories/')) {
            $found[] = "{$use['file']} -> {$use['name']}";
        }
    }

    SourceScan::expectOnlyKnown($found, REGISTER_EXCEPTIONS, 'Read Register through Modules\\Register\\Api');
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

arch('Core never uses Register')
    ->expect('Modules\Core')
    ->not->toUse('Modules\Register');

arch('Register never uses Work hours')
    ->expect('Modules\Register')
    ->not->toUse('Modules\WorkHours');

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
