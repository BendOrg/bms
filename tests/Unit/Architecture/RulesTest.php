<?php

/*
 * Architecture: the rules every module follows (CLAUDE.md, #133, #169). Each test reads the source;
 * none needs the database. Comments and string literals do not count as code, so a rule may be named
 * in a comment or a message.
 */

use Modules\Core\Models\Concerns\AuditsChanges;
use Modules\Core\Models\Concerns\RecordsAudit;
use Modules\Core\Models\Concerns\RefusesBulkWrites;
use Tests\Support\SourceScan;

/** Folders of our own PHP outside config/ (which alone may call env()). */
const OWN_CODE = ['app', 'bootstrap', 'database', 'modules', 'resources', 'routes', 'tests'];

/**
 * The only production files that may use DB::table(). They work on tables no model stands for
 * (audit_head, audit_personal, audit_checkpoint, sessions, password_reset_tokens) or read the trail in bulk; everything
 * else goes through a model, so the audit trail sees it (#169).
 */
const RAW_TABLE_FILES = [
    'modules/Core/Audit/AuditTrail.php',          // the chain's head row, and contact names for a summary
    'modules/Core/Audit/ChainCheck.php',          // reads the whole trail
    'modules/Core/Audit/ChainCheckpoint.php',     // the result of the last chain check, derived from the trail
    'modules/Core/Audit/PersonalText.php',        // wipes personal text in audit_personal on removal
    'modules/Core/Privacy/Removals.php',          // ends a removed person's sessions and password links
    'modules/Core/Logins/EndSessions.php',        // ends sessions
    'modules/Core/Http/Controllers/AuditTrailController.php', // the filter lists of the audit page
];

/** Models that do not use RecordsAudit, with the reason. */
const NOT_AUDITED_MODELS = [
    'Modules\Core\Models\AuditEntry',    // the trail itself: append-only on its own
    'Modules\Core\Models\AuditPersonal', // the trail's personal text: append-only, wiped only by PersonalText
];

/**
 * Audited models that are never withdrawn and have no withdrawal columns: they use AuditsChanges without
 * RecordsAudit's withdraw() and current() (#194), with the reason.
 */
const NOT_WITHDRAWN_MODELS = [
    'Modules\Core\Models\ModuleSwitch',          // rows are only added; the latest switch decides
    'Modules\Core\Models\Policy',                // its versions are withdrawn, not the policy
    'Modules\Core\Models\PolicyVersion',         // withdrawn by its status, through PolicyDrafts
    'Modules\Core\Models\PolicyVersionSetting',  // written once with its version, never changed
    'Modules\Register\Models\OwnerChange',       // a log of what owners and residents changed, only checked
    'Modules\WorkHours\Models\PeriodBillLine',   // written once with its period's billing mark
    'Modules\WorkHours\Models\WhPeriod',         // a minted period, never withdrawn; its version changes only in staging's one-off conversion (#454)
];

/** The access-group keys only seed data may name (StarterGroups, seeders, factories, tests). */
const GROUP_KEYS = ['finance-team', 'admin-team', 'bookkeepers', 'convenors', 'residents', 'house-sitters', 'auditors'];

/** @return list<string> */
function productionCode(): array
{
    return array_values(array_filter(
        SourceScan::files(['app', 'bootstrap', 'database', 'modules', 'resources', 'routes']),
        fn (string $f) => ! SourceScan::isTest($f),
    ));
}

it('calls env() only in config/ and a module\'s config/<key>.php', function () {
    $found = [];
    foreach (SourceScan::files(OWN_CODE) as $file) {
        // A module's own config file is merged config, cached with the rest (#148).
        if (preg_match('#^modules/[A-Za-z]+/config/[a-z]+\.php$#', $file) === 1) {
            continue;
        }
        $found = [...$found, ...SourceScan::grep($file, '/(?<![\w>:$\\\\])env\s*\(/')];
    }

    expect($found)->toBe([], 'env() returns nothing once the server caches config: read config() instead.');
});

arch('modules never call env()')
    ->expect('Modules')
    ->not->toUse('env');

it('never names an access group outside seed data', function () {
    $keys = implode('|', array_map('preg_quote', GROUP_KEYS));
    $found = [];
    foreach (productionCode() as $file) {
        if (str_contains($file, '/Seeders/') || str_starts_with($file, 'database/seeders/') || str_contains($file, '/database/factories/') || str_ends_with($file, '/Access/StarterGroups.php')) {
            continue;
        }
        foreach (explode("\n", SourceScan::code($file, keepStrings: true)) as $i => $line) {
            // 'residents' and 'convenors' are ordinary words too: they count beside an access group only.
            $distinct = preg_match("/['\"](finance-team|admin-team|bookkeepers|house-sitters|auditors)['\"]/", $line) === 1;
            $beside = preg_match("/['\"]({$keys})['\"]/", $line) === 1 && preg_match('/AccessGroup|StarterGroups|inGroup|groupKey|->where\(\s*[\'"]key[\'"]/', $line) === 1;
            if ($distinct || $beside) {
                $found[] = $file.':'.($i + 1).': '.trim($line);
            }
        }
    }

    expect($found)->toBe([], 'Code checks abilities only and never names an access group (CLAUDE.md rule 8).');
});

it('runs no raw SQL statement and no trigger outside migrations', function () {
    $found = [];
    foreach (productionCode() as $file) {
        if (! SourceScan::isMigration($file)) {
            $found = [...$found, ...SourceScan::grep($file, '/DB::(statement|unprepared)\s*\(|->(statement|unprepared)\s*\(/')];
        }
    }
    foreach (SourceScan::files(OWN_CODE) as $file) {
        $found = [...$found, ...SourceScan::grep($file, '/\bCREATE\s+(OR\s+REPLACE\s+)?(DEFINER\s*=\s*\S+\s+)?TRIGGER\b/i', keepStrings: true)];
    }

    expect($found)->toBe([], 'No database triggers, and no hand-written SQL statements outside migrations (CLAUDE.md rule 4).');
});

it('runs no DDL in a test, but for temporary tables', function () {
    $found = [];
    foreach (SourceScan::testCode() as $file) {
        $code = SourceScan::code($file, keepStrings: true);
        // Schema::create only with ->temporary() in its blueprint; every other changing Schema call never.
        if (preg_match_all('/Schema::create\s*\((?:(?!Schema::).)*?\}\s*\)/s', $code, $m, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($m[0] as [$call, $at]) {
                if (! str_contains($call, '->temporary()')) {
                    $found[] = $file.':'.(substr_count(substr($code, 0, $at), "\n") + 1).': Schema::create without ->temporary()';
                }
            }
        }
        $found = [...$found, ...SourceScan::grep($file, '/Schema::(table|drop\w*|rename\w*|disableForeignKeyConstraints|enableForeignKeyConstraints|withoutForeignKeyConstraints)\s*\(/')];
        $found = [...$found, ...SourceScan::grep($file, '/(DB::|->)(statement|unprepared|select|insert|update|delete)\s*\(\s*[\'"]\s*(CREATE|ALTER|DROP|TRUNCATE|RENAME)\b/i', keepStrings: true)];
    }

    expect($found)->toBe([], 'DDL commits the test\'s transaction in MariaDB (CLAUDE.md rule 13).');
});

it('writes to audited tables only through model instances', function () {
    $found = [];
    foreach (productionCode() as $file) {
        if (SourceScan::isMigration($file)) {
            continue;
        }
        // Writes that skip the model events, and with them the audit trail.
        $found = [...$found, ...SourceScan::grep($file, '/(?<!function )\b(withoutEvents|saveQuietly|updateQuietly|deleteQuietly|createQuietly|incrementQuietly|decrementQuietly|forceDelete|forceDeleteQuietly|unsetEventDispatcher)\s*\(/')];
        if (! in_array($file, RAW_TABLE_FILES, true)) {
            $found = [...$found, ...SourceScan::grep($file, '/DB::(table|insert|update|delete)\s*\(/')];
        }
        // A bulk write on a model's query: Model::query()/where()/... or a relation, then ->update() and the like.
        foreach (SourceScan::statements($file) as $statement) {
            $text = $statement['text'];
            $onModelQuery = preg_match('/\b[A-Z]\w*::(query|where\w*|current|whereKey|on)\s*\(|->\w+\(\)\s*->(where\w*\(.*\)\s*->)*(update|delete|increment|decrement|insert|upsert|truncate)\s*\(/', $text) === 1;
            $bulk = preg_match('/->(update|delete|increment|decrement|incrementEach|decrementEach|insert|insertOrIgnore|insertGetId|upsert|truncate|updateOrInsert)\s*\(/', $text) === 1
                || preg_match('/\b[A-Z]\w*::(insert|insertOrIgnore|upsert|truncate)\s*\(/', $text) === 1;
            if ($onModelQuery && $bulk && ! str_contains($text, 'DB::table(')) {
                $found[] = "{$file}:{$statement['line']}: ".mb_substr($text, 0, 160);
            }
        }
    }

    expect(array_values(array_unique($found)))->toBe([], 'Save audited models one instance at a time (CLAUDE.md rules 3 and 9).');
});

it('keeps the list of raw-table files to files that exist', function () {
    foreach (RAW_TABLE_FILES as $file) {
        expect(is_file(SourceScan::root().'/'.$file))->toBeTrue("{$file} is gone: take it off RAW_TABLE_FILES.");
    }
});

it('audits every model', function () {
    $missing = [];
    $models = [];
    foreach (SourceScan::files(['modules/*/Models']) as $file) {
        if (str_contains($file, '/Concerns/')) {
            continue;
        }
        $class = 'Modules\\'.str_replace('/', '\\', substr($file, strlen('modules/'), -4));
        if (! class_exists($class) || (new ReflectionClass($class))->isAbstract()) {
            continue;
        }
        $models[] = $class;
        $uses = class_uses_recursive($class);
        if (in_array($class, NOT_WITHDRAWN_MODELS, true)) {
            if (! in_array(AuditsChanges::class, $uses, true) || in_array(RecordsAudit::class, $uses, true)) {
                $missing[] = "{$class} (never withdrawn: AuditsChanges, not RecordsAudit)";
            }
        } elseif (! in_array(RecordsAudit::class, $uses, true) && ! in_array($class, NOT_AUDITED_MODELS, true)) {
            $missing[] = $class;
        }
        if (! in_array(RefusesBulkWrites::class, class_uses_recursive($class), true)) {
            $missing[] = "{$class} (RefusesBulkWrites)";
        }
    }

    expect($models)->not->toBe([])
        ->and($missing)->toBe([], 'Every record a module adds uses RecordsAudit (CLAUDE.md rule 10).')
        ->and(array_values(array_diff([...NOT_AUDITED_MODELS, ...NOT_WITHDRAWN_MODELS], $models)))->toBe([]);
});

it('makes every seeder refuse production', function () {
    $files = SourceScan::files(['modules/*/Seeders', 'database/seeders']);
    $missing = [];
    foreach ($files as $file) {
        $code = SourceScan::code($file, keepStrings: true);
        // Either the check itself or Core's SeedGuard, which holds it once.
        if (preg_match("/if\s*\(\s*app\(\)->environment\(\s*'production'\s*\)\s*\)\s*\{\s*throw new/", $code) !== 1
            && preg_match('/SeedGuard::refuseProduction\(\)/', $code) !== 1) {
            $missing[] = $file;
        }
    }

    expect($files)->not->toBe([])
        ->and($missing)->toBe([], 'Every seeder refuses production (CLAUDE.md rule 11); SeederGuardTest runs each one.');
});

it('keeps seeders in modules/<Name>/Seeders or database/seeders', function () {
    $found = [];
    foreach (SourceScan::files(['app', 'modules']) as $file) {
        if (! str_contains($file, '/Seeders/') && preg_match('/\bextends\s+(\\\\?Illuminate\\\\Database\\\\)?Seeder\b/', SourceScan::code($file)) === 1) {
            $found[] = $file;
        }
    }

    expect($found)->toBe([]);
});

it('writes policy values outside a draft only in the named places', function () {
    // A setting value goes into a draft, which a second person reviews (#171). These alone write
    // into a version that is already accepted, each for its stated reason.
    $allowed = [
        'modules/Core/Models/PolicyVersionSetting.php',   // defines it
        'modules/Core/Policies/AddSettingToVersions.php', // a new setting, blank only
        'modules/Core/Seeders/PolicySeeding.php',         // made-up data
        'tests/Support/PolicyFixture.php',                // made-up data for tests
    ];
    $found = [];
    foreach (SourceScan::files(OWN_CODE) as $file) {
        if (! in_array($file, $allowed, true)) {
            $found = [...$found, ...SourceScan::grep($file, '/\boutsideDraft\s*\(/')];
        }
    }

    expect($found)->toBe([], 'Policy values go into a draft and are reviewed (CLAUDE.md rule 1).');
});

it('keeps controllers to answering requests: nothing else calls them', function () {
    // Shared logic lives in a service or value class, not on a controller (#163), in every module (#341).
    $found = [];
    foreach (SourceScan::files(['modules']) as $file) {
        if (SourceScan::isTest($file) || str_contains($file, '/routes/')) {
            continue;
        }
        $found = [...$found, ...SourceScan::grep($file, '/\b[A-Z]\w*Controller::(?!class\b)\w+/')];
    }

    expect($found)->toBe([], 'Move what is shared off the controller into a class of its own.');
});

it('works out the Bend date and time through BendDate alone', function () {
    // "Today at Bend" and a moment shown at Bend are BendDate's (#150): no time zone written out, no other today.
    $found = [];
    foreach (SourceScan::files(['app', 'modules', 'resources/views']) as $file) {
        if (SourceScan::isTest($file) || $file === 'modules/Core/Support/BendDate.php') {
            continue;
        }
        $found = [...$found, ...SourceScan::grep($file, "#'Australia/Sydney'|\\btimezone\\(\\s*config\\(\\s*'app\\.timezone'|\\bCarbon(?:Immutable)?::today\\(|\\bnow\\(\\)->timezone\\(#", keepStrings: true)];
    }

    expect($found)->toBe([], 'Use BendDate::today(), BendDate::todayString() or BendDate::local($moment).');
});

it('asks actsAsSystemAdmin() about whoever is acting, so viewing as an access group takes those rights away (#469)', function () {
    $found = [];
    foreach (['app', 'modules', 'resources'] as $folder) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 3)."/{$folder}", FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = $file->getPathname();
            // ViewAsController must work while viewing: it is the way back. LayoutComposer offers it.
            if (! str_ends_with($path, '.php') || str_contains($path, '/tests/') || str_ends_with($path, 'ViewAsController.php') || str_ends_with($path, 'LayoutComposer.php')) {
                continue;
            }
            if (preg_match('/(user\(\)|\$(viewer|actor|inviter))\??->isSystemAdmin\(/', (string) file_get_contents($path)) === 1) {
                $found[] = $path;
            }
        }
    }

    expect($found)->toBe([]);
});
