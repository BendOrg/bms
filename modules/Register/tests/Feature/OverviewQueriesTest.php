<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Contact;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\PolicySignature;

uses(RefreshDatabase::class);

/*
 * The overview, its search and the lot page cost the same number of queries however many households there
 * are (#187): what each row needs is read once for all of them, not once per household.
 */

/** Adds a made-up lot with two households, each with a resident who receives the bills, one of them signed. */
function queriesLot(int $n): Lot
{
    $lot = Lot::factory()->create(['lot_no' => 'Q'.$n]);
    LotOwner::factory()->create(['lot_id' => $lot->id]);
    foreach (['a', 'b'] as $i => $suffix) {
        $household = Household::factory()->create(['lot_id' => $lot->id, 'label' => $n.$suffix]);
        $person = Contact::factory()->create(['first_name' => 'Made-up', 'last_name' => 'Queries'.$n.$suffix]);
        Occupancy::factory()->create(['contact_id' => $person->id, 'household_id' => $household->id, 'role' => 'tenant']);
        if ($i === 0) {
            PolicySignature::factory()->create(['household_id' => $household->id, 'contact_id' => $person->id]);
        }
    }

    return $lot;
}

/** The number of queries a GET makes, asked once first so what a first request reads once is not counted. */
function queriesFor(string $url): int
{
    test()->get($url)->assertOk();
    DB::flushQueryLog();
    DB::enableQueryLog();
    test()->get($url)->assertOk();
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    return $count;
}

it('reads the overview with as many queries for six lots as for two', function () {
    test()->actingAs(Contact::factory()->inGroup('admin-team')->create());
    queriesLot(1);
    queriesLot(2);
    $few = queriesFor('/register');

    foreach (range(3, 6) as $n) {
        queriesLot($n);
    }

    expect(queriesFor('/register'))->toBe($few);
});

it('runs the search with as many queries for six lots as for two', function () {
    test()->actingAs(Contact::factory()->inGroup('admin-team')->create());
    queriesLot(1);
    queriesLot(2);
    $few = queriesFor('/register/search?q=Made-up');

    foreach (range(3, 6) as $n) {
        queriesLot($n);
    }

    expect(queriesFor('/register/search?q=Made-up'))->toBe($few);
});

it('reads a lot page with as many queries for four households as for two', function () {
    test()->actingAs(Contact::factory()->inGroup('admin-team')->create());
    // Register's own queries only: other modules' parts of the page (Work hours' household hours) are theirs.
    app(ModuleRegistry::class)->switchTo('workhours', false, 'Test');
    $lot = queriesLot(1);
    $few = queriesFor("/register/lots/{$lot->id}");

    foreach (['c', 'd'] as $suffix) {
        $household = Household::factory()->create(['lot_id' => $lot->id, 'label' => '1'.$suffix]);
        Occupancy::factory()->create(['household_id' => $household->id, 'role' => 'tenant']);
    }

    expect(queriesFor("/register/lots/{$lot->id}"))->toBe($few);
});
