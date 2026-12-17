<?php

use Modules\Core\Models\Contact;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;

// "Not ended by a day" and "living on a day" are stated once, as scopes, and agree with the row methods (#189, #180).

it('keeps an ownership not ended by a day in step with hasNotEndedBy', function (?string $to, bool $notEnded) {
    $owner = LotOwner::factory()->create(['lot_id' => Lot::factory()->create()->id, 'contact_id' => Contact::factory()->create()->id,
        'owned_from' => '2026-01-01', 'owned_to' => $to]);

    expect(LotOwner::query()->whereKey($owner->id)->notEndedBy('2026-06-01')->exists())->toBe($notEnded)
        ->and($owner->hasNotEndedBy('2026-06-01'))->toBe($notEnded);
})->with([[null, true], ['2026-06-02', true], ['2026-06-01', false], ['2026-05-01', false]]);

it('tells an occupancy not ended by a day, and one living on it', function (string $in, ?string $out, bool $notEnded, bool $living) {
    $household = Household::factory()->create(['lot_id' => Lot::factory()->create()->id]);
    $o = Occupancy::factory()->create(['contact_id' => Contact::factory()->create()->id, 'household_id' => $household->id,
        'role' => 'tenant', 'moved_in' => $in, 'moved_out' => $out]);

    expect(Occupancy::query()->whereKey($o->id)->notEndedBy('2026-06-01')->exists())->toBe($notEnded)
        ->and(Occupancy::query()->whereKey($o->id)->livingOn('2026-06-01')->exists())->toBe($living);
})->with([
    'open' => ['2026-01-01', null, true, true],
    'ends the day after' => ['2026-01-01', '2026-06-02', true, true],
    'ends that day' => ['2026-01-01', '2026-06-01', false, false],
    'begins later' => ['2026-07-01', null, true, false],
]);
