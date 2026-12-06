<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\Organisation;
use Modules\Register\Models\Person;
use Modules\Register\Register\WhoLivesWhere;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('shows a person at the new household only, from the day of a same-day move', function () {
    $person = Person::factory()->create();
    $old = Household::factory()->create();
    $new = Household::factory()->create();
    Occupancy::factory()->create(['person_id' => $person->id, 'household_id' => $old->id, 'moved_in' => '2026-01-01', 'moved_out' => '2026-06-10']);
    Occupancy::factory()->create(['person_id' => $person->id, 'household_id' => $new->id, 'moved_in' => '2026-06-10']);

    $where = new WhoLivesWhere;

    expect($where->householdsOf($person, Carbon::parse('2026-06-09'))->pluck('id')->all())->toBe([$old->id])
        ->and($where->householdsOf($person, Carbon::parse('2026-06-10'))->pluck('id')->all())->toBe([$new->id])
        ->and($where->householdsOf($person, Carbon::parse('2025-12-31'))->all())->toBe([]);
});

it('lists the residents of a household on a day', function () {
    $household = Household::factory()->create();
    $stays = Occupancy::factory()->create(['household_id' => $household->id, 'moved_in' => '2026-01-01']);
    Occupancy::factory()->create(['household_id' => $household->id, 'moved_in' => '2026-01-01', 'moved_out' => '2026-03-01']);
    Occupancy::factory()->create(['household_id' => $household->id, 'moved_in' => '2026-09-01']);

    $residents = (new WhoLivesWhere)->residentsOf($household, Carbon::parse('2026-03-01'));

    expect($residents->pluck('id')->all())->toBe([$stays->id]);
});

it('ignores a withdrawn occupancy', function () {
    $person = Person::factory()->create();
    $household = Household::factory()->create();
    $occupancy = Occupancy::factory()->create(['person_id' => $person->id, 'household_id' => $household->id, 'moved_in' => '2026-01-01']);
    $occupancy->withdraw('Entered by mistake');

    $where = new WhoLivesWhere;

    expect($where->householdsOf($person, Carbon::parse('2026-02-01')))->toBeEmpty()
        ->and($where->residentsOf($household, Carbon::parse('2026-02-01')))->toBeEmpty();
});

it('lists owners on a day, including an organisation with a contact person', function () {
    $lot = Lot::factory()->create();
    $contact = Person::factory()->create();
    $org = Organisation::factory()->create(['contact_person_id' => $contact->id]);
    $past = LotOwner::factory()->create(['lot_id' => $lot->id, 'owned_from' => '2020-01-01', 'owned_to' => '2026-05-01']);
    $current = LotOwner::factory()->forOrganisation($org)->create(['lot_id' => $lot->id, 'owned_from' => '2026-05-01']);

    $where = new WhoLivesWhere;

    expect($where->ownersOf($lot, Carbon::parse('2026-04-30'))->pluck('id')->all())->toBe([$past->id]);

    $owners = $where->ownersOf($lot, Carbon::parse('2026-05-01'));
    expect($owners->pluck('id')->all())->toBe([$current->id])
        ->and($owners->first()->organisation->contact->id)->toBe($contact->id);
});

it('gives a neighbour the lots they live on, sit for or own, and no others', function () {
    $user = Contact::factory()->level(AccessLevel::Neighbour)->create();
    $person = Person::factory()->create(['user_id' => $user->id]);
    $livesOn = Lot::factory()->create();
    $ownsEmpty = Lot::factory()->create();
    $sitsFor = Lot::factory()->create();
    $unrelated = Lot::factory()->create();
    $past = Lot::factory()->create();

    Occupancy::factory()->create(['person_id' => $person->id, 'household_id' => Household::factory()->create(['lot_id' => $livesOn->id])->id, 'moved_in' => '2020-01-01']);
    Occupancy::factory()->create(['person_id' => $person->id, 'household_id' => Household::factory()->create(['lot_id' => $sitsFor->id])->id, 'role' => 'house_sitter', 'moved_in' => '2026-01-01']);
    Occupancy::factory()->create(['person_id' => $person->id, 'household_id' => Household::factory()->create(['lot_id' => $past->id])->id, 'moved_in' => '2010-01-01', 'moved_out' => '2015-01-01']);
    LotOwner::factory()->create(['lot_id' => $ownsEmpty->id, 'person_id' => $person->id, 'owned_from' => '2019-01-01']);
    Household::factory()->create(['lot_id' => $unrelated->id]);

    $ids = (new WhoLivesWhere)->visibleLotIds($user);

    expect($ids)->toEqualCanonicalizing([$livesOn->id, $ownsEmpty->id, $sitsFor->id])
        ->and(array_is_list($ids))->toBeTrue();
});

it('gives a log-in with no person no lots', function () {
    $user = Contact::factory()->level(AccessLevel::Neighbour)->create();

    expect((new WhoLivesWhere)->visibleLotIds($user))->toBe([]);
});

it('leaves out lots that have been withdrawn', function () {
    $user = Contact::factory()->level(AccessLevel::Neighbour)->create();
    $person = Person::factory()->create(['user_id' => $user->id]);
    $kept = Lot::factory()->create();
    $gone = Lot::factory()->create();
    $ownedGone = Lot::factory()->create();
    Occupancy::factory()->create(['person_id' => $person->id, 'household_id' => Household::factory()->create(['lot_id' => $kept->id])->id, 'moved_in' => '2020-01-01']);
    Occupancy::factory()->create(['person_id' => $person->id, 'household_id' => Household::factory()->create(['lot_id' => $gone->id])->id, 'moved_in' => '2020-01-01']);
    LotOwner::factory()->create(['lot_id' => $ownedGone->id, 'person_id' => $person->id, 'owned_from' => '2019-01-01']);
    $gone->withdraw('Entered by mistake');
    $ownedGone->withdraw('Entered by mistake');

    expect((new WhoLivesWhere)->visibleLotIds($user))->toBe([$kept->id]);
});

it('reads the day as a Bend local date whatever zone the caller gives', function () {
    $person = Person::factory()->create();
    $household = Household::factory()->create();
    $lot = $household->lot;
    $occupancy = Occupancy::factory()->create(['person_id' => $person->id, 'household_id' => $household->id, 'moved_in' => '2026-06-11']);
    $owner = LotOwner::factory()->create(['lot_id' => $lot->id, 'person_id' => $person->id, 'owned_from' => '2026-06-11']);

    // 20:00 UTC on the 10th is 06:00 on the 11th in Sydney.
    $on = Carbon::parse('2026-06-10 20:00', 'UTC');
    $where = new WhoLivesWhere;

    expect($where->householdsOf($person, $on)->pluck('id')->all())->toBe([$household->id])
        ->and($where->residentsOf($household, $on)->pluck('id')->all())->toBe([$occupancy->id])
        ->and($where->ownersOf($lot, $on)->pluck('id')->all())->toBe([$owner->id])
        ->and($on->toDateTimeString())->toBe('2026-06-10 20:00:00');
});
