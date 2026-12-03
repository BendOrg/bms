<?php

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Seeders\CoreSeeder;

uses(RefreshDatabase::class);

function seedPassword(): string
{
    return 'made-up-seed-pass';
}

beforeEach(fn () => config(['bms.seed_password' => seedPassword()]));

it('makes one log-in per access level and 20 neighbours', function () {
    $this->seed(CoreSeeder::class);

    foreach (AccessLevel::cases() as $level) {
        $email = str_replace('_', '-', $level->value).'@example.test';
        expect(User::where('email', $email)->where('access_level', $level->value)->count())->toBe(1);
    }
    expect(User::count())->toBe(count(AccessLevel::cases()) + 20);
    expect(User::where('access_level', 'neighbour')->count())->toBe(21);
});

it('uses only example.test addresses and sets every log-in up', function () {
    $this->seed(CoreSeeder::class);

    User::all()->each(function (User $u) {
        expect($u->email)->toEndWith('@example.test');
        expect($u->active)->toBeTrue();
        expect($u->password_set_at)->not->toBeNull();
    });
});

it('throws without SEED_PASSWORD', function () {
    config(['bms.seed_password' => '']);
    $this->seed(CoreSeeder::class);
})->throws(RuntimeException::class, 'SEED_PASSWORD is empty');

it('throws when SEED_PASSWORD is too short', function () {
    config(['bms.seed_password' => 'short']);
    $this->seed(CoreSeeder::class);
})->throws(RuntimeException::class, 'at least 12');

it('throws in production', function () {
    app()->detectEnvironment(fn () => 'production');
    app(DatabaseSeeder::class)->run();
})->throws(RuntimeException::class, 'production');

it('refuses production when run on its own, and writes nothing', function () {
    app()->detectEnvironment(fn () => 'production');

    expect(fn () => (new CoreSeeder)->run())->toThrow(RuntimeException::class, 'APP_ENV is production');
    expect(User::count())->toBe(0);
    expect(AuditEntry::count())->toBe(0);
});

it('lets every seeded log-in log in', function () {
    $this->seed(DatabaseSeeder::class);

    foreach (User::all() as $user) {
        $this->post('/logout');
        $this->post('/login', ['email' => $user->email, 'password' => seedPassword()])->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
    }
});

it('writes audit entries for the seeded log-ins', function () {
    $this->seed(DatabaseSeeder::class);

    expect(AuditEntry::where('module', 'core')->count())->toBeGreaterThanOrEqual(User::count());
});

it('shows the right links on the home page', function () {
    $this->seed(CoreSeeder::class);

    $this->actingAs(User::where('email', 'treasurer@example.test')->first())->get('/')
        ->assertSee('Log-ins')->assertSee('Policy settings')->assertSee('Public holidays')->assertSee('Audit trail');

    $this->actingAs(User::where('email', 'house-sitter@example.test')->first())->get('/')
        ->assertDontSee('Log-ins')->assertDontSee('Policy settings')->assertDontSee('Audit trail')->assertSee('Public holidays');
});
