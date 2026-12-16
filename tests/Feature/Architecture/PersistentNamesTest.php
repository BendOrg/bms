<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Modules\Core\Access\AbilityRegistry;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Core\Settings\SettingRegistry;
use Tests\Support\SourceScan;

/*
 * Persistent names carry their module's code (#141, CLAUDE.md "Persistent names"). Ability keys, setting
 * keys and tables sit in production rows and in the audit trail, and commands, addresses and route names in
 * the crontab, bookmarks and links, so a later module must not take a word another module needs. Core and
 * Register own the shared nouns (contacts, lots, groups, /me, /register) and carry no prefix but their own.
 *
 * The lists below hold today's names that break the rule. They are in production data and are never renamed;
 * a list only shrinks.
 */

/** The modules that own the shared nouns: their tables, abilities, addresses and route names carry no code. */
const BASE_MODULES = ['Core', 'Register'];

/** Ability keys from before the rule, without their module's code. */
const ABILITY_NAME_EXCEPTIONS = [
    'workhours: record-own-hours', 'workhours: record-for-others', 'workhours: add-task', 'workhours: use-board',
    'workhours: manage-any-group-tasks', 'workhours: manage-convened-group-tasks', 'workhours: review-tasks',
    'workhours: receive-task-review-emails', 'workhours: check-convenor-board-jobs', 'workhours: view-any-board-photo',
    'workhours: keep-doubles', 'workhours: view-exemptions', 'workhours: manage-exemptions', 'workhours: manage-paper-sheets',
    'workhours: withdraw-any-entry', 'workhours: manage-group-tasks', 'workhours: withdraw-entry', 'workhours: check-board-job',
    'workhours: withdraw-board-job', 'workhours: view-board-photo',
];

/** Addresses from before the rule outside their module's own path: Work hours' parts of the register's pages. */
const URL_EXCEPTIONS = [
    'WorkHours: POST register/lot-owners/{owner}/currency',
    'WorkHours: POST register/currency-choices/{choice}/withdraw',
    'WorkHours: GET register/role-help',
];

/** @return array<string, array{key: string, code: string, path: string}> each module folder's key, code and URL path */
function moduleNaming(): array
{
    $definitions = app(ModuleRegistry::class)->all();
    $out = [];
    foreach (glob(SourceScan::root().'/modules/*', GLOB_ONLYDIR) ?: [] as $dir) {
        $folder = basename($dir);
        $key = strtolower($folder);
        $out[$folder] = ['key' => $key, 'code' => isset($definitions[$key]) ? $definitions[$key]->code() : $key, 'path' => Str::kebab($folder)];
    }

    return $out;
}

/** @return list<string> the tables a module's migrations create */
function moduleTables(string $folder): array
{
    $tables = [];
    foreach (glob(SourceScan::root()."/modules/{$folder}/database/migrations/*.php") ?: [] as $file) {
        preg_match_all("/Schema::create\(\s*'([a-z0-9_]+)'/", (string) file_get_contents($file), $m);
        $tables = [...$tables, ...$m[1]];
    }

    return $tables;
}

it('gives every module above Core and Register a definition with a short code of its own', function () {
    $definitions = app(ModuleRegistry::class)->all();
    $codes = [];
    foreach (moduleNaming() as $folder => $naming) {
        if (! in_array($folder, BASE_MODULES, true)) {
            expect(isset($definitions[$naming['key']]))->toBeTrue("Module {$folder} defines no ModuleDefinition with key '{$naming['key']}'.");
        }
        expect(preg_match('/^[a-z]{2,10}$/', $naming['code']))->toBe(1, "Module {$folder}'s code '{$naming['code']}' is not 2 to 10 lowercase letters.");
        $codes[] = $naming['code'];
    }

    expect(array_unique($codes))->toHaveCount(count($codes), 'Two modules share a code.');
});

it('starts every setting key with its module\'s code', function () {
    $codes = array_column(moduleNaming(), 'code', 'key');
    $found = [];
    foreach (app(SettingRegistry::class)->all() as $setting) {
        $code = $codes[$setting->module] ?? null;
        if ($code === null || ! str_starts_with($setting->key, "{$code}.")) {
            $found[] = "{$setting->module}: {$setting->key}";
        }
    }

    expect($found)->toBe([], 'A setting key is "<code>.<snake_case_name>", with the code of the module it names.');
});

it('puts the module\'s code in the ability keys of every module above Core and Register', function () {
    $found = [];
    foreach (moduleNaming() as $folder => $naming) {
        if (in_array($folder, BASE_MODULES, true)) {
            continue;
        }
        foreach (app(AbilityRegistry::class)->forModule($naming['key']) as $ability) {
            if (! in_array($naming['code'], explode('-', $ability->key), true)) {
                $found[] = "{$naming['key']}: {$ability->key}";
            }
        }
    }

    SourceScan::expectOnlyKnown($found, ABILITY_NAME_EXCEPTIONS, 'An ability key is "<verb>-<code>-<noun>", such as view-wh-periods');
});

it('starts every table of a module above Core and Register with its code, and no other module uses that prefix', function () {
    $naming = moduleNaming();
    $found = [];
    foreach ($naming as $folder => $own) {
        foreach (moduleTables($folder) as $table) {
            if (! in_array($folder, BASE_MODULES, true) && ! str_starts_with($table, "{$own['code']}_")) {
                $found[] = "{$folder}: {$table} does not start with {$own['code']}_";
            }
            foreach ($naming as $otherFolder => $other) {
                if ($otherFolder !== $folder && ! in_array($otherFolder, BASE_MODULES, true) && str_starts_with($table, "{$other['code']}_")) {
                    $found[] = "{$folder}: {$table} carries {$otherFolder}'s prefix {$other['code']}_";
                }
            }
        }
    }

    expect($found)->toBe([]);
});

it('starts every module command with its code, or bms: for Core', function () {
    $naming = moduleNaming();
    $found = [];
    foreach (Artisan::all() as $name => $command) {
        if (preg_match('/^Modules\\\\([^\\\\]+)\\\\/', $command::class, $m) !== 1) {
            continue;
        }
        $prefixes = [$naming[$m[1]]['code'].':', ...($m[1] === 'Core' ? ['bms:'] : [])];
        if (! Str::startsWith($name, $prefixes)) {
            $found[] = "{$m[1]}: {$name}";
        }
    }

    expect($found)->toBe([], 'A command is "<code>:<name>"; Core\'s site-wide commands may use "bms:".');
});

it('keeps every page of a module above Core and Register under its own path, and names its routes with its code', function () {
    $naming = moduleNaming();
    $found = [];
    foreach (Route::getRoutes() as $route) {
        if (preg_match('/^Modules\\\\([^\\\\]+)\\\\/', $route->getActionName(), $m) !== 1 || in_array($m[1], BASE_MODULES, true)) {
            continue;
        }
        $own = $naming[$m[1]];
        $uri = $route->uri();
        if ($uri !== $own['path'] && ! str_starts_with($uri, "{$own['path']}/")) {
            $found[] = "{$m[1]}: ".implode('|', array_diff($route->methods(), ['HEAD']))." {$uri}";
        }
        $name = $route->getName();
        if ($name !== null && ! str_starts_with($name, "{$own['code']}.")) {
            $found[] = "{$m[1]}: route name {$name}";
        }
    }

    SourceScan::expectOnlyKnown($found, URL_EXCEPTIONS, 'A module\'s pages sit under /<kebab-name>/ and its route names start "<code>."');
});

it('names every route, Core\'s and Register\'s with their own code too, so views and redirects use route() (#223)', function () {
    $naming = moduleNaming();
    $found = [];
    foreach (Route::getRoutes() as $route) {
        $name = $route->getName();
        $what = implode('|', array_diff($route->methods(), ['HEAD'])).' '.$route->uri();
        if (preg_match('/^Modules\\\\([^\\\\]+)\\\\/', $route->getActionName(), $m) === 1) {
            if ($name === null || ! str_starts_with($name, "{$naming[$m[1]]['code']}.")) {
                $found[] = "{$m[1]}: {$what} is named ".($name ?? 'nothing');
            }
        } elseif ($name === null && $route->uri() !== 'up') {
            // The app's own routes (the home page) need a name too; Laravel's health check needs none.
            $found[] = "app: {$what} has no name";
        }
    }

    expect($found)->toBe([], 'Name every route "<code>.<name>", such as wh.periods.show or register.lots.show.');
});

it('writes no address of a page into a view, a controller or a menu: they use route() (#223)', function () {
    $prefixes = [];
    foreach (Route::getRoutes() as $route) {
        $first = explode('/', $route->uri())[0];
        if ($first !== '' && ! in_array($first, ['up', 'storage'], true)) {
            $prefixes[preg_replace('/\..*$/', '', $first)] = true;
        }
    }
    $pattern = '~(?:href|action|hx-(?:get|post|patch|put|delete))="/(?:'.implode('|', array_map('preg_quote', array_keys($prefixes))).')\b'
        .'|redirect\(\s*[\'"]/~';
    $found = [];
    foreach (SourceScan::files(['modules', 'resources/views']) as $file) {
        if (str_contains($file, '/tests/') || str_contains($file, '/routes/')) {
            continue;
        }
        $found = [...$found, ...SourceScan::grep($file, $pattern, keepStrings: true)];
    }

    expect($found)->toBe([], 'Use route(\'<name>\', $parameters, false) in views and redirect()->route() in controllers.');
});
