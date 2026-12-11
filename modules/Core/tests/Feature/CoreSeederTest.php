<?php

use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Models\PolicySetting;
use Modules\Core\Seeders\CoreSeeder;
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

it('makes one log-in for each access level except Former resident, and nothing else', function () {
    $this->seed(CoreSeeder::class);

    // Nobody starts as a former resident: the nightly job sets that level when someone leaves.
    foreach (AccessLevel::invitable() as $level) {
        $email = str_replace('_', '-', $level->value).'@example.test';
        expect(Contact::where('email', $email)->where('access_level', $level->value)->count())->toBe(1);
    }
    expect(Contact::count())->toBe(count(AccessLevel::invitable()));
});

it('leaves the register, settings and work hours empty by default', function () {
    $this->seed(DatabaseSeeder::class);

    expect(Contact::count())->toBe(count(AccessLevel::invitable()));
    expect(Lot::count())->toBe(0);
    expect(PolicySetting::count())->toBe(0);
    expect(Project::count())->toBe(0);
});

it('builds the made-up register and work hours on request', function () {
    $this->seed(DatabaseSeeder::class);
    $this->seed(DemoSeeder::class);

    expect(Contact::where('access_level', 'neighbour')->count())->toBe(22);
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
        ->and($org->access_level)->toBe(AccessLevel::None);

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

    // A former resident who can still sign in, with the day they left.
    $former = Contact::where('access_level', 'former_resident')->firstOrFail();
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

    $this->actingAs(Contact::where('email', 'treasurer@example.test')->first())->get('/')
        ->assertSee('href="/contacts"', false)->assertDontSee('Log-ins')->assertSee('Policy settings')->assertSee('Audit trail');

    $this->actingAs(Contact::where('email', 'house-sitter@example.test')->first())->get('/')
        ->assertDontSee('href="/contacts"', false)->assertDontSee('Policy settings')->assertDontSee('Audit trail');
});
