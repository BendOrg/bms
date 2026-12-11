<?php

use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Lot;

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
