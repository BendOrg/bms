<?php

use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('refuses to seed in production', function () {
    app()->detectEnvironment(fn () => 'production');

    expect(fn () => (new DatabaseSeeder)->run())
        ->toThrow(RuntimeException::class, 'APP_ENV is production');
    expect(App\Models\User::count())->toBe(0);
});

it('seeds outside production', function () {
    config(['bms.seed_password' => 'made-up-seed-pass']);
    app()->detectEnvironment(fn () => 'staging');

    (new DatabaseSeeder)->run();

    expect(App\Models\User::count())->toBeGreaterThan(0);
});
