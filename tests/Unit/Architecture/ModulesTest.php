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

use Illuminate\Support\Str;
use Tests\Support\SourceScan;

/** Each module and the modules it may use. A new module must be added here before its code passes. */
const MODULE_LAYERS = [
    'Core' => [],
    'Groups' => ['Core'],
    'Register' => ['Core', 'Groups'],
    'WorkHours' => ['Core', 'Groups', 'Register'],
];

/**
 * Uses that break the layers today, as "file -> class".
 */
const LAYER_EXCEPTIONS = [];

/** Uses of another module's controllers and middleware, as "file -> class". */
const HTTP_EXCEPTIONS = [];

/**
 * Other modules read Register through Modules\Register\Api alone (RegisterReader, the checks other modules add to and
 * its events), so Register's rules are stated once (#132). Seeders and factories build made-up data across modules and
 * are left out. Other modules' uses of Register outside its Api today, as "file -> class":
 */
const REGISTER_EXCEPTIONS = [];

/**
 * Groups' classes another module may name outside Modules\Groups\Api (#365): Group, as the target of a relation (a
 * project belongs to a group) and as what Groups hands out, never queried outside Groups (see the test on Group::
 * below); Members\GroupMemberships, a person's memberships and their sync, which the register's contact pages and
 * leavers job use; and GroupMembership, what that relation hands out (the leavers report names the groups a leaver
 * left). Everything else is read through Modules\Groups\Api (Groups and the checks other modules add to), so Groups'
 * rules are stated once (#132). Seeders and factories are left out, as for Register.
 */
const GROUPS_OPEN = ['Modules\Groups\Models\Group', 'Modules\Groups\Models\GroupMembership', 'Modules\Groups\Members\GroupMemberships'];

/** Other modules' uses of Groups outside its Api and GROUPS_OPEN today, as "file -> class". */
const GROUPS_EXCEPTIONS = [];

/** @return list<array{file: string, module: string, line: int, name: string, target: string}> */
function layersCrossModuleNames(): array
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
function layersModuleKeys(): array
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
function layersTableOwners(): array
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
function layersModuleNamedBy(string $text, bool $isTableArgument = false): ?string
{
    static $byKey = null, $byCode = null, $tables = null;
    if ($byKey === null) {
        $byKey = $byCode = [];
        foreach (layersModuleKeys() as $folder => $names) {
            $byKey[$names['key']] = $folder;
            $byCode[$names['code']] = $folder;
        }
        $tables = layersTableOwners();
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
function layersTableArguments(string $file): array
{
    preg_match_all("/\b(?:table|from|join|leftJoin|rightJoin|exists|unique|ContactReference)\(\s*'([a-z0-9_]+)'/", SourceScan::code($file, keepStrings: true), $m);

    return $m[1];
}

/**
 * Names in strings that break the layers today, as "file -> text". Migrations are left out: they are frozen once
 * released.
 */
const STRING_NAME_EXCEPTIONS = [];

it('names no route, view, setting or table of a module above it in a string', function () {
    $found = [];
    foreach (SourceScan::moduleCode() as $file) {
        if (SourceScan::isMigration($file)) {
            continue;
        }
        $module = (string) SourceScan::module($file);
        $named = [
            ...array_map(fn (array $s) => [$s['text'], false], SourceScan::strings($file)),
            ...array_map(fn (string $t) => [$t, true], layersTableArguments($file)),
        ];
        foreach ($named as [$text, $isTable]) {
            $target = layersModuleNamedBy($text, $isTable);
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
        use Modules\Groups\{Api\Groups, Models\Group};
        $x = app('Modules\WorkHours\Tasks\TaskNotifier');
        $y = "Modules\\WorkHours\\Board\\BoardJobs";
        $z = route('wh.periods.show');
        PHP);
    try {
        expect(array_column(SourceScan::moduleNames($file), 'name'))->toBe([
            'Modules\WorkHours\Models\Entry', 'Modules\Core\Models\Contact',
            'Modules\Groups\Api\Groups', 'Modules\Groups\Models\Group',
            'Modules\WorkHours\Tasks\TaskNotifier', 'Modules\WorkHours\Board\BoardJobs',
        ])->and(layersModuleNamedBy('wh.periods.show'))->toBe('WorkHours')
            ->and(layersModuleNamedBy('workhours::register.role-help'))->toBe('WorkHours')
            ->and(layersModuleNamedBy('register.me'))->toBe('Register')
            ->and(layersModuleNamedBy('wh_entries'))->toBe('WorkHours')
            ->and(layersModuleNamedBy('lots'))->toBeNull()
            ->and(layersModuleNamedBy('lots', isTableArgument: true))->toBe('Register')
            ->and(layersModuleNamedBy('exists:lots,id'))->toBe('Register')
            ->and(layersModuleNamedBy('app.timezone'))->toBeNull();
    } finally {
        @unlink(SourceScan::root().'/'.$file);
    }
});

it('keeps every module to the modules below it', function () {
    $found = [];
    foreach (layersCrossModuleNames() as $use) {
        if (! in_array($use['target'], MODULE_LAYERS[$use['module']] ?? [], true) && ! str_contains($use['name'], '\\tests\\')) {
            $found[] = "{$use['file']} -> {$use['name']}";
        }
    }

    SourceScan::expectOnlyKnown($found, LAYER_EXCEPTIONS, 'A module uses a module it may not (see MODULE_LAYERS)');
});

it('keeps each module\'s controllers and middleware to itself', function () {
    $found = [];
    foreach (layersCrossModuleNames() as $use) {
        if (str_starts_with($use['name'], "Modules\\{$use['target']}\\Http\\")) {
            $found[] = "{$use['file']} -> {$use['name']}";
        }
    }

    SourceScan::expectOnlyKnown($found, HTTP_EXCEPTIONS, 'A module uses another module\'s Http classes');
});

it('reads Register through its Api, not its models or services', function () {
    $found = [];
    foreach (layersCrossModuleNames() as $use) {
        if (str_starts_with($use['name'], 'Modules\\Register\\') && ! str_starts_with($use['name'], 'Modules\\Register\\Api\\')
            && ! str_contains($use['file'], '/Seeders/') && ! str_contains($use['file'], '/database/factories/')) {
            $found[] = "{$use['file']} -> {$use['name']}";
        }
    }

    SourceScan::expectOnlyKnown($found, REGISTER_EXCEPTIONS, 'Read Register through Modules\\Register\\Api');
});

it('reads Groups through its Api, not its models or services (#365)', function () {
    $found = [];
    foreach (layersCrossModuleNames() as $use) {
        if (str_starts_with($use['name'], 'Modules\\Groups\\') && ! str_starts_with($use['name'], 'Modules\\Groups\\Api\\')
            && ! in_array($use['name'], GROUPS_OPEN, true)
            && ! str_contains($use['file'], '/Seeders/') && ! str_contains($use['file'], '/database/factories/')) {
            $found[] = "{$use['file']} -> {$use['name']}";
        }
    }

    SourceScan::expectOnlyKnown($found, GROUPS_EXCEPTIONS, 'Read Groups through Modules\\Groups\\Api');
});

it('never queries the groups outside Groups, nor restates which group is current', function () {
    // Group is open as a relation target and as what Groups hands out; finding, locking and "current" are Groups' (#132).
    $found = [];
    foreach (SourceScan::moduleCode() as $file) {
        if (in_array(SourceScan::module($file), ['Core', 'Groups'], true) || str_contains($file, '/Seeders/') || str_contains($file, '/database/factories/')) {
            continue;
        }
        $found = [...$found,
            ...SourceScan::grep($file, '/\bGroup::(?!class\b)\w+/'),
            ...SourceScan::grep($file, "/whereHas\\(\\s*'(?:[\\w.]+\\.)?group'\\s*,\\s*(?:static\\s+)?(?:fn|function)\\b/", keepStrings: true),
        ];
    }

    expect($found)->toBe([], 'Use Modules\\Groups\\Api\\Groups: find(), lock(), current() and onlyCurrent().');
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
            // Only a real module counts: a test may name a made-up one (MakeModuleTest) or the root namespace.
            $target = explode('\\', $use['name'])[1] ?? '';
            if (array_key_exists($target, MODULE_LAYERS) && ! in_array($target, $allowed, true)) {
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

arch('Core never uses Groups')
    ->expect('Modules\Core')
    ->not->toUse('Modules\Groups');

arch('Groups never uses Register or Work hours')
    ->expect('Modules\Groups')
    ->not->toUse(['Modules\Register', 'Modules\WorkHours']);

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

/*
 * What is left of code in the views, counted (#220). A view gets ready values from its controller, a page
 * builder (LotPage), a view composer (TaskRowComposer) or a label() method: no rule, no service and no
 * module class is looked up in it, and the viewer comes in as a value, never from auth() or Gate::. An
 * @php that only names a value for the layout may stay, which is what the shared components mostly do.
 * Each count may fall, never rise: when one falls, lower it here.
 */
const VIEW_CODE_LIMITS = [
    '@php' => 58,
    'Modules\\' => 0,
    'Gate::' => 0,
    'auth()' => 0,
];

it('keeps code in the views from growing (#220)', function () {
    $found = array_fill_keys(array_keys(VIEW_CODE_LIMITS), []);
    foreach (SourceScan::files(['modules/*/resources/views', 'resources/views']) as $file) {
        // Blade comments name classes to explain a view; they run nothing.
        $view = preg_replace('/\{\{--.*?--\}\}/s', '', SourceScan::read($file));
        foreach (array_keys(VIEW_CODE_LIMITS) as $code) {
            $pattern = match ($code) {
                '@php' => '/(?<![\w@])@php\b/',
                'Modules\\' => '/\bModules\\\\/',
                'Gate::' => '/\bGate::/',
                'auth()' => '/\bauth\(\)/',
            };
            for ($n = preg_match_all($pattern, (string) $view); $n > 0; $n--) {
                $found[$code][] = $file;
            }
        }
    }

    foreach (VIEW_CODE_LIMITS as $code => $limit) {
        $count = count($found[$code]);
        expect($count)->toBeLessThanOrEqual($limit, "{$code} in the views: {$count}, more than {$limit}. Work the value out in the controller, "
            .'a page builder or a view composer and pass it in (#220). In: '.implode(', ', array_unique($found[$code])));
        expect($count)->toBe($limit, "{$code} in the views fell to {$count}: lower its limit in VIEW_CODE_LIMITS to match.");
    }
});
