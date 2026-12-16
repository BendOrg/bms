<?php

use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Lot;
use Tests\Support\SourceScan;

uses(RefreshDatabase::class);

it('refuses to seed in production', function () {
    app()->detectEnvironment(fn () => 'production');

    expect(fn () => (new DatabaseSeeder)->run())
        ->toThrow(RuntimeException::class, 'APP_ENV is production');
    expect(Contact::count())->toBe(0);
});

it('seeds outside production', function () {
    config(['bms.seed_password' => 'made-up-seed-pass']);
    app()->detectEnvironment(fn () => 'staging');

    (new DatabaseSeeder)->run();

    expect(Contact::count())->toBeGreaterThan(0);
});

it('refuses the made-up demo data in production', function () {
    app()->detectEnvironment(fn () => 'production');

    expect(fn () => (new DemoSeeder)->run())
        ->toThrow(RuntimeException::class, 'APP_ENV is production');
    expect(Lot::count())->toBe(0);
});

it('refuses production in every seeder there is', function (string $class) {
    app()->detectEnvironment(fn () => 'production');
    $before = DB::table('audit_entries')->count();

    expect(fn () => app($class)->run())->toThrow(RuntimeException::class, 'APP_ENV is production')
        ->and(DB::table('audit_entries')->count())->toBe($before);
})->with(function () {
    $classes = [];
    foreach (SourceScan::files(['modules/*/Seeders', 'database/seeders']) as $file) {
        $namespace = preg_match('/^namespace\s+([^;]+);/m', SourceScan::read($file), $m) === 1 ? $m[1] : '';
        $class = $namespace.'\\'.basename($file, '.php');
        if (class_exists($class) && is_subclass_of($class, Seeder::class) && ! (new ReflectionClass($class))->isAbstract()) {
            $classes[$class] = [$class];
        }
    }

    return $classes;
});
