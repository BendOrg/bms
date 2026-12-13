<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\Contact;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Policies\PolicyRegistry;
use Modules\Core\Seeders\CoreSeeder;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\FinalAccount;
use Modules\Register\Models\Group;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\PolicySignature;
use Modules\Register\Seeders\RegisterSeeder;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['bms.seed_password' => 'made-up-seed-pass']);
    $this->seed(CoreSeeder::class);
});

it('runs twice without error and does not duplicate the register', function () {
    $this->seed(RegisterSeeder::class);
    $lots = Lot::count();
    $people = Contact::count();

    $this->seed(RegisterSeeder::class);

    expect(Lot::count())->toBe($lots)->and(Contact::count())->toBe($people);
});

it('refuses to run in production', function () {
    app()->detectEnvironment(fn () => 'production');

    expect(fn () => (new RegisterSeeder)->run())->toThrow(RuntimeException::class, 'production');
    expect(Lot::count())->toBe(0);
});

it('leaves the Residents log-in unconfirmed, living somewhere', function () {
    $this->seed(RegisterSeeder::class);

    $person = Contact::where('email', 'residents@example.test')->firstOrFail();

    expect($person->details_confirmed_at)->toBeNull()
        ->and(Occupancy::where('contact_id', $person->id)->whereNull('moved_out')->count())->toBe(1);
});

it('gives the named log-ins and every resident a home and a phone, and confirms all but the Residents log-in', function () {
    $this->seed(RegisterSeeder::class);
    $residents = AccessGroup::query()->where('key', 'residents')->sole()->members()->pluck('contact_id')->all();

    $checked = 0;
    foreach (Contact::all() as $user) {
        // The carer who lives off Bend has a log-in and no home on purpose.
        if ($user->email === 'carer.elsewhere@example.test') {
            continue;
        }
        if (in_array($user->email, ['residents@example.test', 'house-sitters@example.test', 'admin-team@example.test', 'finance-team@example.test'], true) || in_array($user->id, $residents, true)) {
            $checked++;
            expect($user->phone)->not->toBeNull("{$user->email} has a phone")
                ->and(Occupancy::where('contact_id', $user->id)->exists())->toBeTrue("{$user->email} lives somewhere");
            expect($user->details_confirmed_at === null)->toBe($user->email === 'residents@example.test');
        }
    }
    expect($checked)->toBeGreaterThanOrEqual(4);
});

it('puts the house-sitter in as a house-sitter', function () {
    $this->seed(RegisterSeeder::class);

    $person = Contact::where('email', 'house-sitters@example.test')->firstOrFail();

    expect(Occupancy::where('contact_id', $person->id)->where('role', 'house_sitter')->whereNull('moved_out')->exists())->toBeTrue();
});

it('seeds the lots, owners, groups, agreements and open work', function () {
    $this->seed(RegisterSeeder::class);

    expect(Lot::count())->toBe(12)
        ->and(Lot::whereIn('id', Household::query()->select('lot_id')->groupBy('lot_id')->havingRaw('count(*) > 1'))->count())->toBe(1)
        ->and(Contact::where('organisation_name', 'Made-up Housing Co-op')->where('login', 'none')->whereIn('id', LotOwner::query()->select('contact_id'))->count())->toBe(1)
        ->and(Group::count())->toBe(2)
        ->and(PolicySignature::count())->toBeGreaterThan(Household::count() / 2)
        ->and(FinalAccount::whereNull('done_on')->count())->toBe(1)
        ->and(Contact::count())->toBeGreaterThanOrEqual(25)
        // The made-up child has two parents, one of them living off Bend.
        ->and(CarerLink::current()->where('contact_id', Contact::where('first_name', 'Made-up Child')->value('id'))->count())->toBe(2);

    $core = PolicyVersion::inForce(app(PolicyRegistry::class)->row('bms-application'), '2026-12-01');
    expect($core->in_effect_from->toDateString())->toBe('2016-07-01')
        ->and(PolicyVersion::query()->where('policy_id', $core->policy_id)->count())->toBe(1)
        // CoreSeeder's two settings policies, and one version of the Electricity Agreement, which every seeded signature is for.
        ->and(PolicyVersion::query()->count())->toBe(3)
        ->and($core->values()['core.leaving_user_months'])->toBe('3')
        ->and($core->values()['core.groups_not_leaving'])->toBe('auditors,bookkeepers');
});

it('uses only made-up contact details', function () {
    $this->seed(RegisterSeeder::class);

    expect(Contact::whereNotNull('email')->where('email', 'not like', '%@example.test')->count())->toBe(0)
        ->and(Contact::whereNotNull('phone')->where('phone', 'not like', '0400 000 0%')->count())->toBe(0);
});
