<?php

use Modules\Core\Models\Contact;
use Modules\Register\Models\FinalAccount;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\Occupancy;
use Tests\Support\PolicyFixture;

/** @return array{0: Contact, 1: Occupancy, 2: Household} the person, their current home, and the new household */
function mifeLivesElsewhere(string $role = 'tenant', array $home = []): array
{
    PolicyFixture::set('work-contributions', ['wh.roles_owing' => 'owner,tenant,family'], '2020-01-01');
    test()->actingAs(Contact::factory()->inGroup('admin-team')->create());

    $person = Contact::factory()->withoutLogin()->create(['first_name' => 'Made-up', 'last_name' => 'Mover']);
    $old = Household::factory()->create(['lot_id' => Lot::factory()->create(['lot_no' => '5'])->id, 'label' => 'House 5']);
    $occupancy = Occupancy::factory()->create($home + [
        'contact_id' => $person->id, 'household_id' => $old->id, 'role' => $role, 'moved_in' => '2024-01-01',
    ]);
    $new = Household::factory()->create(['lot_id' => Lot::factory()->create(['lot_no' => '1'])->id, 'label' => '1b']);

    return [$person, $occupancy, $new];
}

function mifeMoveInForm(Contact $person, array $over = []): array
{
    return $over + ['contact_id' => (string) $person->id, 'role' => 'tenant', 'moved_in' => now()->timezone('Australia/Sydney')->toDateString()];
}

it('stops without saving when the person already lives in another household', function () {
    [$person, $home, $new] = mifeLivesElsewhere();

    $this->from("/register/households/{$new->id}/move-in")
        ->post("/register/households/{$new->id}/move-in", mifeMoveInForm($person))
        ->assertRedirect("/register/households/{$new->id}/move-in")
        ->assertSessionHasErrors(['lives_elsewhere' => 'Made-up Mover already lives in House 5 (Lot 5).']);

    expect(Occupancy::query()->where('household_id', $new->id)->exists())->toBeFalse()
        ->and($home->fresh()->moved_out)->toBeNull();
});

it('shows the warning with a move-out button and a cancel link', function () {
    [$person, $home, $new] = mifeLivesElsewhere();

    $this->from("/register/households/{$new->id}/move-in")->followingRedirects()
        ->post("/register/households/{$new->id}/move-in", mifeMoveInForm($person))->assertOk()
        ->assertSeeText('Made-up Mover already lives in House 5 (Lot 5).')
        ->assertSee('name="move_out_elsewhere"', false)->assertSee("/register/lots/{$new->lot_id}", false)
        ->assertDontSee('>Save</button>', false);
});

it('moves them out of the other household on the moving-in date when asked', function () {
    [$person, $home, $new] = mifeLivesElsewhere();
    $today = now()->timezone('Australia/Sydney')->toDateString();

    $this->post("/register/households/{$new->id}/move-in", mifeMoveInForm($person, ['move_out_elsewhere' => '1']))
        ->assertRedirect("/register/lots/{$new->lot_id}")->assertSessionHasNoErrors()
        ->assertSessionHas('status', 'Made-up Mover now lives in 1b, and has moved out of House 5. A final account is now on the list of final accounts to do.');

    expect($home->fresh()->moved_out->toDateString())->toBe($today)
        ->and(FinalAccount::query()->where('occupancy_id', $home->id)->exists())->toBeTrue()
        ->and(Occupancy::query()->where('household_id', $new->id)->whereNull('moved_out')->sole()->contact_id)->toBe($person->id);
});

it('does not warn about a visit or house-sit elsewhere', function () {
    [$person, $stay, $new] = mifeLivesElsewhere('visitor', ['expected_until' => '2030-01-01']);

    $this->post("/register/households/{$new->id}/move-in", mifeMoveInForm($person))->assertSessionHasNoErrors();

    expect($stay->fresh()->moved_out)->toBeNull();
});

it('does not warn when they only come to stay as a visitor', function () {
    [$person, $home, $new] = mifeLivesElsewhere();

    $this->post("/register/households/{$new->id}/move-in", mifeMoveInForm($person, ['role' => 'visitor', 'expected_until' => '2030-01-01']))->assertSessionHasNoErrors();

    expect($home->fresh()->moved_out)->toBeNull();
});

it('refuses to move them out on a future date or before they moved in there', function () {
    [$person, $home, $new] = mifeLivesElsewhere();

    $future = now()->timezone('Australia/Sydney')->addMonth()->toDateString();
    $this->post("/register/households/{$new->id}/move-in", mifeMoveInForm($person, ['moved_in' => $future, 'move_out_elsewhere' => '1']))
        ->assertSessionHasErrors('lives_elsewhere');
    $this->post("/register/households/{$new->id}/move-in", mifeMoveInForm($person, ['moved_in' => '2023-06-01', 'move_out_elsewhere' => '1']))
        ->assertSessionHasErrors('lives_elsewhere');

    expect($home->fresh()->moved_out)->toBeNull()
        ->and(Occupancy::query()->where('household_id', $new->id)->exists())->toBeFalse();
});

it("needs an expected end date for a visitor or house-sitter on the officer's form, as on the owner's (#279)", function (string $role) {
    [$person, $home, $new] = mifeLivesElsewhere();

    $this->post("/register/households/{$new->id}/move-in", mifeMoveInForm($person, ['role' => $role]))
        ->assertSessionHasErrors(['expected_until' => 'A visitor or house-sitter needs an expected end date.']);
    expect(Occupancy::query()->where('household_id', $new->id)->exists())->toBeFalse();

    $this->post("/register/households/{$new->id}/move-in", mifeMoveInForm($person, ['role' => $role, 'expected_until' => '2030-01-01']))
        ->assertSessionHasNoErrors();
    expect(Occupancy::query()->where('household_id', $new->id)->sole()->expected_until->toDateString())->toBe('2030-01-01');
})->with(['visitor', 'house_sitter']);

it("leaves the expected end date optional for anyone else on the officer's form, and says on the form who needs it (#279)", function () {
    [$person, $home, $new] = mifeLivesElsewhere();

    $this->get("/register/households/{$new->id}/move-in")->assertOk()
        ->assertSeeText('Expected end')->assertSeeText('(needed for a visitor or house-sitter)');
    $this->post("/register/households/{$new->id}/move-in", mifeMoveInForm($person, ['role' => 'tenant', 'move_out_elsewhere' => '1']))
        ->assertSessionHasNoErrors();
});
