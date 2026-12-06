<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\Contact;
use Modules\Core\Models\PolicySetting;
use Modules\Core\Seeders\CoreSeeder;
use Modules\Register\Models\ChangeRequest;
use Modules\Register\Models\ElectricityAgreement;
use Modules\Register\Models\FinalAccount;
use Modules\Register\Models\Group;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\Organisation;
use Modules\Register\Models\Person;
use Modules\Register\Seeders\RegisterSeeder;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['bms.seed_password' => 'made-up-seed-pass']);
    $this->seed(CoreSeeder::class);
});

it('runs twice without error and does not duplicate the register', function () {
    $this->seed(RegisterSeeder::class);
    $lots = Lot::count();
    $people = Person::count();

    $this->seed(RegisterSeeder::class);

    expect(Lot::count())->toBe($lots)->and(Person::count())->toBe($people);
});

it('refuses to run in production', function () {
    app()->detectEnvironment(fn () => 'production');

    expect(fn () => (new RegisterSeeder)->run())->toThrow(RuntimeException::class, 'production');
    expect(Lot::count())->toBe(0);
});

it('links the neighbour log-in to an unconfirmed person who lives somewhere', function () {
    $this->seed(RegisterSeeder::class);

    $person = Person::where('user_id', Contact::where('email', 'neighbour@example.test')->value('id'))->firstOrFail();

    expect($person->details_confirmed_at)->toBeNull()
        ->and(Occupancy::where('person_id', $person->id)->whereNull('moved_out')->count())->toBe(1);
});

it('gives the named log-ins and every neighbour a person, and confirms all but the neighbour', function () {
    $this->seed(RegisterSeeder::class);

    $checked = 0;
    foreach (Contact::all() as $user) {
        $person = Person::where('user_id', $user->id)->first();
        if (in_array($user->email, ['neighbour@example.test', 'house-sitter@example.test', 'secretary@example.test', 'treasurer@example.test'], true) || $user->access_level === AccessLevel::Neighbour) {
            $checked++;
            expect($person)->not->toBeNull("{$user->email} has a person")
                ->and($person->email)->toBe($user->email);
            expect($person->details_confirmed_at === null)->toBe($user->email === 'neighbour@example.test');
        }
    }
    expect($checked)->toBeGreaterThanOrEqual(4);
});

it('puts the house-sitter in as a house-sitter', function () {
    $this->seed(RegisterSeeder::class);

    $person = Person::where('user_id', Contact::where('email', 'house-sitter@example.test')->value('id'))->firstOrFail();

    expect(Occupancy::where('person_id', $person->id)->where('role', 'house_sitter')->whereNull('moved_out')->exists())->toBeTrue();
});

it('seeds the lots, owners, groups, agreements and open work', function () {
    $this->seed(RegisterSeeder::class);

    expect(Lot::count())->toBe(12)
        ->and(Lot::whereIn('id', Household::query()->select('lot_id')->groupBy('lot_id')->havingRaw('count(*) > 1'))->count())->toBe(1)
        ->and(Organisation::where('name', 'Made-up Housing Co-op')->whereNotNull('contact_person_id')->count())->toBe(1)
        ->and(Group::count())->toBe(2)
        ->and(ElectricityAgreement::count())->toBeGreaterThan(Household::count() / 2)
        ->and(FinalAccount::whereNull('done_on')->count())->toBe(1)
        ->and(ChangeRequest::whereNull('done_on')->count())->toBe(1)
        ->and(Person::count())->toBeGreaterThanOrEqual(25);

    $setting = PolicySetting::where('setting_key', 'wh.roles_owing')->firstOrFail();
    expect($setting->value)->toBe('owner,tenant,family')->and($setting->effective_from->toDateString())->toBe('2026-01-01');
});

it('uses only made-up contact details', function () {
    $this->seed(RegisterSeeder::class);

    expect(Person::whereNotNull('email')->where('email', 'not like', '%@example.test')->count())->toBe(0)
        ->and(Person::whereNotNull('phone')->where('phone', 'not like', '0400 000 0%')->count())->toBe(0);
});
