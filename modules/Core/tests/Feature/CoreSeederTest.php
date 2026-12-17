<?php

use Database\Seeders\DatabaseSeeder;
use Modules\Core\Access\LoginKind;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Seeders\CoreSeeder;
use Modules\Core\Seeders\PolicySeeding;

function seedPassword(): string
{
    return 'made-up-seed-pass';
}

beforeEach(fn () => config(['bms.seed_password' => seedPassword()]));

it('makes the starter groups and one log-in in each, the Finance Team one a system admin, and no other contacts', function () {
    $this->seed(CoreSeeder::class);

    // Nobody starts as a leaving user: the nightly job sets that when someone leaves.
    foreach (StarterGroups::all() as $group) {
        $user = Contact::where('email', "{$group['key']}@example.test")->sole();
        $kind = $group['key'] === 'finance-team' ? LoginKind::SystemAdmin : LoginKind::User;
        expect($user->login)->toBe($kind)
            ->and(AccessGroup::query()->where('key', $group['key'])->sole()->members()->pluck('contact_id')->all())->toBe([$user->id]);
    }
    expect(Contact::count())->toBe(7)
        ->and(AccessGroup::count())->toBe(7);
});

it('refuses production in the policy seeding itself, and writes nothing', function () {
    app()->detectEnvironment(fn () => 'production');

    expect(fn () => PolicySeeding::seed('work-contributions'))->toThrow(RuntimeException::class, 'APP_ENV is production');
    expect(PolicyVersion::count())->toBe(0);
});

it('uses only example.test addresses and sets every log-in up', function () {
    $this->seed(CoreSeeder::class);

    Contact::all()->each(function (Contact $u) {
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
    expect(Contact::count())->toBe(0);
    expect(AuditEntry::count())->toBe(0);
});

it('lets every seeded log-in log in', function () {
    $this->seed(DatabaseSeeder::class);

    foreach (Contact::all() as $user) {
        $this->post('/logout');
        $this->post('/login', ['email' => $user->email, 'password' => seedPassword()])->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
    }
});

it('writes audit entries for the seeded log-ins', function () {
    $this->seed(DatabaseSeeder::class);

    expect(AuditEntry::where('module', 'core')->count())->toBeGreaterThanOrEqual(Contact::count());
});

it('shows the right links on the home page', function () {
    $this->seed(CoreSeeder::class);

    $this->actingAs(Contact::where('email', 'finance-team@example.test')->first())->get('/')
        ->assertSee('href="/contacts"', false)->assertDontSee('Log-ins')->assertSee('Policies')->assertSee('Audit trail');

    $this->actingAs(Contact::where('email', 'house-sitters@example.test')->first())->get('/')
        ->assertDontSee('href="/contacts"', false)->assertDontSee('Policies')->assertDontSee('Audit trail');
});
