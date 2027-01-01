<?php

use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Register\Models\FinalAccount;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\PolicySignature;
use Modules\Register\Occupancy\WhoLivesWhere;

function mistakeEditor(string $level = 'admin-team'): Contact
{
    $user = Contact::factory()->inGroup($level)->create();
    test()->actingAs($user);

    return $user;
}

function mistakeHousehold(): Household
{
    return Household::factory()->create([
        'lot_id' => Lot::factory()->create(['lot_no' => 'L42'])->id,
        'label' => '42a',
    ]);
}

it('withdraws a mistaken future move-in, after which the person can be withdrawn', function () {
    mistakeEditor();
    $household = mistakeHousehold();
    $person = Contact::factory()->withoutLogin()->create(['first_name' => 'Made-up', 'last_name' => 'Typo']);
    $occupancy = Occupancy::factory()->create([
        'contact_id' => $person->id, 'household_id' => $household->id, 'role' => 'tenant',
        'moved_in' => now()->timezone('Australia/Sydney')->addMonths(2)->toDateString(),
    ]);

    // Not moved in yet, so there is no move-out to give: the person cannot be withdrawn while it stands.
    $this->patch("/contacts/{$person->id}/withdraw", ['reason' => 'Typed twice'])->assertSessionHasErrors('reason');

    $this->post("/register/occupancies/{$occupancy->id}/withdraw", ['reason' => 'Wrong household'])
        ->assertRedirect("/register/lots/{$household->lot_id}")->assertSessionHasNoErrors();

    $occupancy->refresh();
    expect($occupancy->withdrawn_at)->not->toBeNull()->and($occupancy->withdrawal_reason)->toBe('Wrong household');
    expect(AuditEntry::where('action', 'withdraw')->where('subject_type', $occupancy->getMorphClass())->where('subject_id', $occupancy->id)->count())->toBe(1);

    $this->patch("/contacts/{$person->id}/withdraw", ['reason' => 'Typed twice'])->assertSessionHasNoErrors();
    expect($person->fresh()->withdrawn_at)->not->toBeNull();
});

it('withdraws the open final account with the occupancy, in one go, and leaves a done one', function () {
    mistakeEditor();
    $household = mistakeHousehold();
    $occupancy = Occupancy::factory()->create(['household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2025-01-01', 'moved_out' => '2026-11-01']);
    $open = (new FinalAccount)->forceFill(['occupancy_id' => $occupancy->id, 'raised_on' => '2026-11-01']);
    $open->save();
    $other = Occupancy::factory()->create(['household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2025-01-01', 'moved_out' => '2026-11-01']);
    $done = (new FinalAccount)->forceFill(['occupancy_id' => $other->id, 'raised_on' => '2026-11-01', 'done_on' => '2026-11-10']);
    $done->save();

    $this->post("/register/occupancies/{$occupancy->id}/withdraw", ['reason' => 'Never lived here'])->assertSessionHasNoErrors();
    $this->post("/register/occupancies/{$other->id}/withdraw", ['reason' => 'Typed twice'])->assertSessionHasNoErrors();

    expect($open->fresh()->withdrawn_at)->not->toBeNull()
        ->and($open->fresh()->withdrawal_reason)->toBe('Never lived here')
        ->and($done->fresh()->withdrawn_at)->toBeNull()
        ->and(FinalAccount::current()->whereNull('done_on')->count())->toBe(0);
});

it('needs a reason to withdraw', function () {
    mistakeEditor();
    $occupancy = Occupancy::factory()->create();
    $owner = LotOwner::factory()->create();
    $agreement = PolicySignature::factory()->create();

    $this->post("/register/occupancies/{$occupancy->id}/withdraw", ['reason' => '  '])->assertSessionHasErrors('reason');
    $this->post("/register/lot-owners/{$owner->id}/withdraw", [])->assertSessionHasErrors('reason');
    $this->post("/register/signatures/{$agreement->id}/withdraw", [])->assertSessionHasErrors('reason');

    expect($occupancy->fresh()->withdrawn_at)->toBeNull()
        ->and($owner->fresh()->withdrawn_at)->toBeNull()
        ->and($agreement->fresh()->withdrawn_at)->toBeNull();
});

it('keeps those who do not edit the register from withdrawing entries (403)', function (string $level) {
    mistakeEditor($level);
    $occupancy = Occupancy::factory()->create();
    $owner = LotOwner::factory()->create();
    $agreement = PolicySignature::factory()->create();

    $this->post("/register/occupancies/{$occupancy->id}/withdraw", ['reason' => 'x'])->assertForbidden();
    $this->post("/register/lot-owners/{$owner->id}/withdraw", ['reason' => 'x'])->assertForbidden();
    $this->post("/register/signatures/{$agreement->id}/withdraw", ['reason' => 'x'])->assertForbidden();

    expect($occupancy->fresh()->withdrawn_at)->toBeNull()
        ->and($owner->fresh()->withdrawn_at)->toBeNull()
        ->and($agreement->fresh()->withdrawn_at)->toBeNull();
})->with(['residents', 'house-sitters', 'convenors', 'bookkeepers', 'auditors']);

it('shows the withdraw control on the lot page to editors only', function () {
    $household = mistakeHousehold();
    $occupancy = Occupancy::factory()->create(['household_id' => $household->id]);
    $owner = LotOwner::factory()->create(['lot_id' => $household->lot_id]);
    $agreement = PolicySignature::factory()->create(['household_id' => $household->id]);

    mistakeEditor();
    $this->followingRedirects()->get("/register/lots/{$household->lot_id}")->assertOk()
        ->assertSee('data-dialog-open="withdraw-', false)
        ->assertSee("/register/occupancies/{$occupancy->id}/withdraw")
        ->assertSee("/register/lot-owners/{$owner->id}/withdraw")
        ->assertSee("/register/signatures/{$agreement->id}/withdraw");

    mistakeEditor('bookkeepers');
    $this->followingRedirects()->get("/register/lots/{$household->lot_id}")->assertOk()->assertDontSee('data-dialog-open="withdraw-', false);
});

it('drops withdrawn entries from the lot page, the overview, the CSV and what a neighbour may see', function () {
    $household = mistakeHousehold();
    $login = Contact::factory()->inGroup('residents')->create(['first_name' => 'Made-up', 'last_name' => 'Mistaken']);
    $person = $login;
    $occupancy = Occupancy::factory()->create(['contact_id' => $person->id, 'household_id' => $household->id, 'role' => 'tenant']);
    $ownerPerson = Contact::factory()->create(['first_name' => 'Made-up', 'last_name' => 'Wrongowner']);
    $owner = LotOwner::factory()->create(['lot_id' => $household->lot_id, 'contact_id' => $ownerPerson->id]);
    $agreement = PolicySignature::factory()->create(['household_id' => $household->id]);
    $where = app(WhoLivesWhere::class);
    expect($where->visibleLotIds($login))->toBe([$household->lot_id]);

    mistakeEditor();
    $this->followingRedirects()->get("/register/lots/{$household->lot_id}")->assertSee('Mistaken')->assertSee('Wrongowner')->assertSee('Electricity Agreement v1, signed by');
    $this->get('/register')->assertSee('Mistaken')->assertSee('Wrongowner');
    expect($this->get('/register/residents.csv')->streamedContent())->toContain('Mistaken');

    $this->post("/register/occupancies/{$occupancy->id}/withdraw", ['reason' => 'Wrong lot'])->assertSessionHasNoErrors();
    $this->post("/register/lot-owners/{$owner->id}/withdraw", ['reason' => 'Wrong lot'])->assertSessionHasNoErrors();
    $this->post("/register/signatures/{$agreement->id}/withdraw", ['reason' => 'Wrong household'])->assertSessionHasNoErrors();

    $this->followingRedirects()->get("/register/lots/{$household->lot_id}")->assertOk()
        ->assertDontSee('Mistaken')->assertDontSee('Wrongowner')->assertDontSee('Electricity Agreement v1, signed by')
        ->assertSeeTextInOrder(['Electricity Agreement', 'not signed', 'Nobody receives the bills']);
    $this->get('/register')->assertDontSee('Mistaken')->assertDontSee('Wrongowner');
    expect($this->get('/register/residents.csv')->streamedContent())->not->toContain('Mistaken');
    expect($where->visibleLotIds($login->fresh()))->toBe([]);
    expect(AuditEntry::where('action', 'withdraw')->count())->toBe(3);
});
