<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\Contact;
use Modules\Core\Models\PolicySetting;
use Modules\Core\Seeders\CoreSeeder;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\ElectricityAgreement;
use Modules\Register\Models\FinalAccount;
use Modules\Register\Models\Group;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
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

it('leaves the neighbour log-in unconfirmed, living somewhere', function () {
    $this->seed(RegisterSeeder::class);

    $person = Contact::where('email', 'neighbour@example.test')->firstOrFail();

    expect($person->details_confirmed_at)->toBeNull()
        ->and(Occupancy::where('contact_id', $person->id)->whereNull('moved_out')->count())->toBe(1);
});

it('gives the named log-ins and every neighbour a home and a phone, and confirms all but the neighbour', function () {
    $this->seed(RegisterSeeder::class);

    $checked = 0;
    foreach (Contact::all() as $user) {
        // The carer who lives off Bend has a log-in and no home on purpose.
        if ($user->email === 'carer.elsewhere@example.test') {
            continue;
        }
        if (in_array($user->email, ['neighbour@example.test', 'house-sitter@example.test', 'secretary@example.test', 'treasurer@example.test'], true) || $user->access_level === AccessLevel::Neighbour) {
            $checked++;
            expect($user->phone)->not->toBeNull("{$user->email} has a phone")
                ->and(Occupancy::where('contact_id', $user->id)->exists())->toBeTrue("{$user->email} lives somewhere");
            expect($user->details_confirmed_at === null)->toBe($user->email === 'neighbour@example.test');
        }
    }
    expect($checked)->toBeGreaterThanOrEqual(4);
});

it('puts the house-sitter in as a house-sitter', function () {
    $this->seed(RegisterSeeder::class);

    $person = Contact::where('email', 'house-sitter@example.test')->firstOrFail();

    expect(Occupancy::where('contact_id', $person->id)->where('role', 'house_sitter')->whereNull('moved_out')->exists())->toBeTrue();
});

it('seeds the lots, owners, groups, agreements and open work', function () {
    $this->seed(RegisterSeeder::class);

    expect(Lot::count())->toBe(12)
        ->and(Lot::whereIn('id', Household::query()->select('lot_id')->groupBy('lot_id')->havingRaw('count(*) > 1'))->count())->toBe(1)
        ->and(Contact::where('organisation_name', 'Made-up Housing Co-op')->where('access_level', 'none')->whereIn('id', LotOwner::query()->select('contact_id'))->count())->toBe(1)
        ->and(Group::count())->toBe(2)
        ->and(ElectricityAgreement::count())->toBeGreaterThan(Household::count() / 2)
        ->and(FinalAccount::whereNull('done_on')->count())->toBe(1)
        ->and(Contact::count())->toBeGreaterThanOrEqual(25)
        // The made-up child has two parents, one of them living off Bend.
        ->and(CarerLink::current()->where('contact_id', Contact::where('first_name', 'Made-up Child')->value('id'))->count())->toBe(2);

    $setting = PolicySetting::where('setting_key', 'wh.roles_owing')->firstOrFail();
    expect($setting->value)->toBe('owner,tenant,family')->and($setting->effective_from->toDateString())->toBe('2026-01-01');
    expect(PolicySetting::where('setting_key', 'core.former_resident_months')->value('value'))->toBe('3')
        ->and(PolicySetting::where('setting_key', 'core.levels_not_leaving')->value('value'))->toBe('auditor,bookkeeper');
});

it('uses only made-up contact details', function () {
    $this->seed(RegisterSeeder::class);

    expect(Contact::whereNotNull('email')->where('email', 'not like', '%@example.test')->count())->toBe(0)
        ->and(Contact::whereNotNull('phone')->where('phone', 'not like', '0400 000 0%')->count())->toBe(0);
});
