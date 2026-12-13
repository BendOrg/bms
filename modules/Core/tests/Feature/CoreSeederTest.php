<?php

use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Access\LoginKind;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Policy;
use Modules\Core\Models\PolicySetting;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Seeders\CoreSeeder;
use Modules\Core\Seeders\PolicySeeding;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Models\Project;

uses(RefreshDatabase::class);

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

it('seeds an accepted version of each settings policy, and leaves the register and work hours empty', function () {
    $this->seed(DatabaseSeeder::class);

    expect(Contact::count())->toBe(7);
    expect(Lot::count())->toBe(0);
    expect(PolicySetting::count())->toBe(0);
    expect(Project::count())->toBe(0);

    foreach (['bms-application', 'work-contributions'] as $key) {
        $version = Policy::query()->where('key', $key)->sole()->versions()->sole();
        expect($version->status)->toBe(PolicyVersion::ACCEPTED)
            ->and($version->in_effect_from->toDateString())->toBe('2016-07-01')
            ->and($version->values())->toBe(PolicySeeding::VALUES[$key]);
    }
    // The Electricity Agreement comes only with the demo data.
    expect(Policy::query()->where('kind', Policy::DOCUMENT)->count())->toBe(0);
    expect(setting('wh.hours_per_period'))->toBe('24');
});

it('shows a seeded log-in the work-hours page straight after the default seed', function () {
    $this->seed(DatabaseSeeder::class);

    $this->actingAs(Contact::where('email', 'residents@example.test')->firstOrFail())
        ->get('/work-hours')->assertOk()->assertDontSee('No policy setting');
});

it('seeds the same policy versions once, whichever seeder runs first', function () {
    $this->seed(DatabaseSeeder::class);
    $this->seed(DemoSeeder::class);

    expect(PolicyVersion::query()->whereHas('policy', fn ($q) => $q->where('kind', Policy::SETTINGS))->count())->toBe(2);
});

it('refuses production in the policy seeding itself, and writes nothing', function () {
    app()->detectEnvironment(fn () => 'production');

    expect(fn () => PolicySeeding::seed('work-contributions'))->toThrow(RuntimeException::class, 'APP_ENV is production');
    expect(PolicyVersion::count())->toBe(0);
});

it('builds the made-up register and work hours on request', function () {
    $this->seed(DatabaseSeeder::class);
    $this->seed(DemoSeeder::class);

    // The Residents' seeded log-in, the 20 made-up residents and the off-site carer.
    expect(AccessGroup::query()->where('key', 'residents')->sole()->members()->count())->toBe(22);
    expect(Lot::count())->toBe(12);
    expect(Project::count())->toBeGreaterThan(0);
});

it('builds the made-up contacts on request', function () {
    $this->seed(DatabaseSeeder::class);
    $this->seed(DemoSeeder::class);

    // An organisation owns a lot, and shares its email with its contact person.
    $org = Contact::where('organisation_name', 'Made-up Housing Co-op')->firstOrFail();
    $person = Contact::whereNull('organisation_name')->where('first_name', 'Made-up Contact')->firstOrFail();
    expect(LotOwner::where('contact_id', $org->id)->count())->toBe(1)
        ->and($org->email)->toBe($person->email)
        ->and($org->login)->toBe(LoginKind::None);

    // A child with two carers, one of them off Bend.
    $child = Contact::where('first_name', 'Made-up Child')->firstOrFail();
    expect(CarerLink::current()->where('contact_id', $child->id)->count())->toBe(2);

    // A tenant with no email, looked after by a carer who lives elsewhere and keeps a log-in.
    $tenant = Contact::where('first_name', 'Made-up Tenant')->firstOrFail();
    $carerLink = CarerLink::current()->where('contact_id', $tenant->id)->firstOrFail();
    $carer = Contact::findOrFail($carerLink->carer_contact_id);
    expect($tenant->email)->toBeNull()
        ->and(Occupancy::where('contact_id', $tenant->id)->where('role', 'tenant')->whereNull('moved_out')->count())->toBe(1)
        ->and($carer->hasLogin())->toBeTrue()
        ->and(Occupancy::where('contact_id', $carer->id)->count())->toBe(0);

    // A leaving user who can still sign in, with the day they left.
    $former = Contact::where('login', 'leaving_user')->firstOrFail();
    expect($former->active)->toBeTrue()->and($former->left_on)->not->toBeNull()
        ->and($former->email)->toEndWith('@example.test');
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
