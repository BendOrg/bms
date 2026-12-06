<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Register\Models\ElectricityAgreement;
use Modules\Register\Models\FinalAccount;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\Person;
use Modules\Register\Register\WhoLivesWhere;

uses(RefreshDatabase::class);

function mistakeEditor(AccessLevel $level = AccessLevel::Secretary): Contact
{
    $user = Contact::factory()->level($level)->create();
    test()->actingAs($user);

    return $user;
}

function mistakeHousehold(): Household
{
    return Household::factory()->create([
        'lot_id' => Lot::factory()->create(['lot_no' => 'L42', 'street_no' => '42'])->id,
        'label' => '42a',
    ]);
}

it('withdraws a mistaken future move-in, after which the person can be withdrawn', function () {
    mistakeEditor();
    $household = mistakeHousehold();
    $person = Person::factory()->create(['first_name' => 'Made-up', 'last_name' => 'Typo']);
    $occupancy = Occupancy::factory()->create([
        'person_id' => $person->id, 'household_id' => $household->id, 'role' => 'tenant',
        'moved_in' => now()->timezone('Australia/Sydney')->addMonths(2)->toDateString(),
    ]);

    // Not moved in yet, so there is no move-out to give: the person cannot be withdrawn while it stands.
    $this->post("/register/people/{$person->id}/withdraw", ['reason' => 'Typed twice'])->assertSessionHasErrors('reason');

    $this->post("/register/occupancies/{$occupancy->id}/withdraw", ['reason' => 'Wrong household'])
        ->assertRedirect("/register/lots/{$household->lot_id}")->assertSessionHasNoErrors();

    $occupancy->refresh();
    expect($occupancy->withdrawn_at)->not->toBeNull()->and($occupancy->withdrawal_reason)->toBe('Wrong household');
    expect(AuditEntry::where('action', 'withdraw')->where('subject_type', $occupancy->getMorphClass())->where('subject_id', $occupancy->id)->count())->toBe(1);

    $this->post("/register/people/{$person->id}/withdraw", ['reason' => 'Typed twice'])->assertSessionHasNoErrors();
    expect($person->fresh()->withdrawn_at)->not->toBeNull();
});

it('withdraws the open final account with the occupancy, in one go, and leaves a done one', function () {
    mistakeEditor();
    $household = mistakeHousehold();
    $occupancy = Occupancy::factory()->create(['household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2025-01-01', 'moved_out' => '2026-11-01']);
    $open = new FinalAccount(['occupancy_id' => $occupancy->id, 'raised_on' => '2026-11-01']);
    $open->save();
    $other = Occupancy::factory()->create(['household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2025-01-01', 'moved_out' => '2026-11-01']);
    $done = new FinalAccount(['occupancy_id' => $other->id, 'raised_on' => '2026-11-01', 'done_on' => '2026-11-10']);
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
    $agreement = ElectricityAgreement::factory()->create();

    $this->post("/register/occupancies/{$occupancy->id}/withdraw", ['reason' => '  '])->assertSessionHasErrors('reason');
    $this->post("/register/lot-owners/{$owner->id}/withdraw", [])->assertSessionHasErrors('reason');
    $this->post("/register/agreements/{$agreement->id}/withdraw", [])->assertSessionHasErrors('reason');

    expect($occupancy->fresh()->withdrawn_at)->toBeNull()
        ->and($owner->fresh()->withdrawn_at)->toBeNull()
        ->and($agreement->fresh()->withdrawn_at)->toBeNull();
});

it('keeps those who do not edit the register from withdrawing entries (403)', function (AccessLevel $level) {
    mistakeEditor($level);
    $occupancy = Occupancy::factory()->create();
    $owner = LotOwner::factory()->create();
    $agreement = ElectricityAgreement::factory()->create();

    $this->post("/register/occupancies/{$occupancy->id}/withdraw", ['reason' => 'x'])->assertForbidden();
    $this->post("/register/lot-owners/{$owner->id}/withdraw", ['reason' => 'x'])->assertForbidden();
    $this->post("/register/agreements/{$agreement->id}/withdraw", ['reason' => 'x'])->assertForbidden();

    expect($occupancy->fresh()->withdrawn_at)->toBeNull()
        ->and($owner->fresh()->withdrawn_at)->toBeNull()
        ->and($agreement->fresh()->withdrawn_at)->toBeNull();
})->with([AccessLevel::Neighbour, AccessLevel::HouseSitter, AccessLevel::Convenor, AccessLevel::Bookkeeper, AccessLevel::Auditor]);

it('shows the withdraw control on the lot page to editors only', function () {
    $household = mistakeHousehold();
    $occupancy = Occupancy::factory()->create(['household_id' => $household->id]);
    $owner = LotOwner::factory()->create(['lot_id' => $household->lot_id]);
    $agreement = ElectricityAgreement::factory()->create(['household_id' => $household->id]);

    mistakeEditor();
    $this->get("/register/lots/{$household->lot_id}")->assertOk()
        ->assertSee('Withdraw (a mistake)')
        ->assertSee("/register/occupancies/{$occupancy->id}/withdraw")
        ->assertSee("/register/lot-owners/{$owner->id}/withdraw")
        ->assertSee("/register/agreements/{$agreement->id}/withdraw");

    mistakeEditor(AccessLevel::Bookkeeper);
    $this->get("/register/lots/{$household->lot_id}")->assertOk()->assertDontSee('Withdraw (a mistake)');
});

it('drops withdrawn entries from the lot page, the overview, the CSV and what a neighbour may see', function () {
    $household = mistakeHousehold();
    $login = Contact::factory()->level(AccessLevel::Neighbour)->create();
    $person = Person::factory()->create(['first_name' => 'Made-up', 'last_name' => 'Mistaken', 'user_id' => $login->id]);
    $occupancy = Occupancy::factory()->create(['person_id' => $person->id, 'household_id' => $household->id, 'role' => 'tenant']);
    $ownerPerson = Person::factory()->create(['first_name' => 'Made-up', 'last_name' => 'Wrongowner']);
    $owner = LotOwner::factory()->create(['lot_id' => $household->lot_id, 'person_id' => $ownerPerson->id]);
    $agreement = ElectricityAgreement::factory()->create(['household_id' => $household->id, 'version' => '9.9']);
    $where = app(WhoLivesWhere::class);
    expect($where->visibleLotIds($login))->toBe([$household->lot_id]);

    mistakeEditor();
    $this->get("/register/lots/{$household->lot_id}")->assertSee('Mistaken')->assertSee('Wrongowner')->assertSee('v9.9');
    $this->get('/register')->assertSee('Mistaken')->assertSee('Wrongowner');
    expect($this->get('/register/residents.csv')->streamedContent())->toContain('Mistaken');

    $this->post("/register/occupancies/{$occupancy->id}/withdraw", ['reason' => 'Wrong lot'])->assertSessionHasNoErrors();
    $this->post("/register/lot-owners/{$owner->id}/withdraw", ['reason' => 'Wrong lot'])->assertSessionHasNoErrors();
    $this->post("/register/agreements/{$agreement->id}/withdraw", ['reason' => 'Wrong household'])->assertSessionHasNoErrors();

    $this->get("/register/lots/{$household->lot_id}")->assertOk()
        ->assertDontSee('Mistaken')->assertDontSee('Wrongowner')->assertDontSee('v9.9')
        ->assertSee('no Electricity Agreement on file');
    $this->get('/register')->assertDontSee('Mistaken')->assertDontSee('Wrongowner');
    expect($this->get('/register/residents.csv')->streamedContent())->not->toContain('Mistaken');
    expect($where->visibleLotIds($login->fresh()))->toBe([]);
    expect(AuditEntry::where('action', 'withdraw')->count())->toBe(3);
});
