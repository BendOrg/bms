<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Contact;
use Modules\Register\Api\Groups;
use Modules\Register\Api\RegisterReader;
use Modules\Register\Models\Group;
use Modules\Register\Models\GroupMembership;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;

uses(RefreshDatabase::class);

/*
 * The read surface other modules use (#132). Its one date rule: the register's end date is the first day no
 * longer there; a record gives the last day, and a range counts both its ends.
 */

function apiDay(string $ymd): CarbonImmutable
{
    return CarbonImmutable::parse($ymd);
}

it('gives the current lots in natural order and their current households', function () {
    $ten = Lot::factory()->create(['lot_no' => '10']);
    $two = Lot::factory()->create(['lot_no' => '2']);
    Lot::factory()->create(['lot_no' => '5'])->withdraw('Entered by mistake');
    $home = Household::factory()->create(['lot_id' => $two->id, 'label' => 'Front']);
    Household::factory()->create(['lot_id' => $two->id])->withdraw('Entered by mistake');

    $reader = new RegisterReader;

    expect(array_map(fn ($l) => $l->lotNo, $reader->lots()))->toBe(['2', '10'])
        ->and(array_keys($reader->households([$two->id, $ten->id])))->toBe([$home->id])
        ->and($reader->households([$two->id])[$home->id]->lotId)->toBe($two->id)
        ->and($reader->householdLabels([$home->id]))->toBe([$home->id => 'Front']);
});

it('reads stays between two dates with their last day, leaving out withdrawn ones', function () {
    $household = Household::factory()->create();
    $person = Contact::factory()->create();
    // Moved out on 1 July: the last day there is 30 June.
    $left = Occupancy::factory()->create(['household_id' => $household->id, 'contact_id' => $person->id, 'moved_in' => '2026-01-01', 'moved_out' => '2026-07-01']);
    Occupancy::factory()->create(['household_id' => $household->id, 'moved_in' => '2026-01-01'])->withdraw('Entered by mistake');

    $reader = new RegisterReader;

    expect($reader->staysBetween(apiDay('2026-07-01'), apiDay('2026-12-31')))->toBe([])
        ->and($stays = $reader->staysBetween(apiDay('2026-06-30'), apiDay('2026-12-31')))->toHaveCount(1)
        ->and($stays[0]->id)->toBe($left->id)
        ->and($stays[0]->from->toDateString())->toBe('2026-01-01')
        ->and($stays[0]->to->toDateString())->toBe('2026-06-30')
        ->and($stays[0]->home)->toBeTrue()
        ->and($reader->staysBetween(apiDay('2026-01-01'), apiDay('2026-01-01'), contactId: $person->id + 1000))->toBe([]);
});

it('tells homes from stays', function () {
    $household = Household::factory()->create();
    $person = Contact::factory()->create();
    Occupancy::factory()->create(['household_id' => $household->id, 'contact_id' => $person->id, 'role' => 'visitor', 'moved_in' => '2026-01-01']);

    $reader = new RegisterReader;

    expect($reader->staysBetween(apiDay('2026-03-01'), apiDay('2026-03-31'), contactId: $person->id)[0]->home)->toBeFalse()
        ->and($reader->homesBetween($person->id, apiDay('2026-03-01'), apiDay('2026-03-31')))->toBe([]);
});

it('reads ownerships between two dates with their last day', function () {
    $lot = Lot::factory()->create();
    $owner = LotOwner::factory()->create(['lot_id' => $lot->id, 'owned_from' => '2026-01-01', 'owned_to' => '2026-07-01']);

    $reader = new RegisterReader;
    $found = $reader->ownershipsBetween(apiDay('2026-06-30'), apiDay('2026-06-30'), [$lot->id], (int) $owner->contact_id);

    expect($found)->toHaveCount(1)
        ->and($found[0]->id)->toBe($owner->id)
        ->and($found[0]->to->toDateString())->toBe('2026-06-30')
        ->and($reader->ownershipsBetween(apiDay('2026-07-01'), apiDay('2026-07-31'), [$lot->id]))->toBe([]);
});

it('names the housemates of a person on a day, the person among them', function () {
    $household = Household::factory()->create();
    $me = Contact::factory()->create();
    $mate = Contact::factory()->create();
    $gone = Contact::factory()->create();
    Occupancy::factory()->create(['household_id' => $household->id, 'contact_id' => $me->id, 'moved_in' => '2026-01-01']);
    Occupancy::factory()->create(['household_id' => $household->id, 'contact_id' => $mate->id, 'moved_in' => '2026-01-01']);
    Occupancy::factory()->create(['household_id' => $household->id, 'contact_id' => $gone->id, 'moved_in' => '2026-01-01', 'moved_out' => '2026-03-01']);

    $ids = (new RegisterReader)->housemateIds($me->id, apiDay('2026-03-01'));
    sort($ids);

    expect($ids)->toBe([$me->id, $mate->id]);
});

it('gives the current groups by label and their convenors', function () {
    $parent = Group::factory()->create(['name' => 'Made-up Land']);
    $child = Group::factory()->create(['name' => 'Made-up Bees', 'parent_id' => $parent->id]);
    Group::factory()->create(['name' => 'Made-up Gone'])->withdraw('Folded');
    $convenor = Contact::factory()->create();
    GroupMembership::factory()->create(['group_id' => $child->id, 'contact_id' => $convenor->id, 'group_role' => 'convenor']);
    GroupMembership::factory()->create(['group_id' => $child->id, 'group_role' => 'member']);

    $groups = new Groups;

    expect($groups->current()->map(fn (Group $g) => $g->label())->all())->toBe(['Made-up Land', 'Made-up Land › Made-up Bees'])
        ->and($groups->convenorIds($child))->toBe([$convenor->id])
        ->and($groups->convenes($convenor->id, $child))->toBeTrue()
        ->and($groups->convenes($convenor->id, $parent))->toBeFalse();
});
