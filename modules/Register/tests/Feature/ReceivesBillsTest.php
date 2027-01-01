<?php

use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Household;
use Modules\Register\Models\Occupancy;

function rblBillsEditor(): Contact
{
    $user = Contact::factory()->inGroup('admin-team')->create();
    test()->actingAs($user);

    return $user;
}

function rblLivesIn(Household $household, string $first, string $role = 'tenant', string $from = '2020-01-01', array $over = []): Occupancy
{
    return Occupancy::factory()->create($over + [
        'household_id' => $household->id, 'role' => $role, 'moved_in' => $from,
        'contact_id' => Contact::factory()->withoutLogin()->create(['first_name' => $first, 'last_name' => 'Resident'])->id,
    ]);
}

/** @return list<int> */
function rblBillsTicked(Household $household): array
{
    return Occupancy::current()->where('household_id', $household->id)->where('receives_bills', true)->orderBy('id')->pluck('id')->all();
}

it('ticks the first resident who makes their home in the household, never a visitor', function () {
    $household = Household::factory()->create();
    $visitor = rblLivesIn($household, 'Visiting', 'visitor', over: ['expected_until' => '2030-01-01']);
    $first = rblLivesIn($household, 'First');
    $second = rblLivesIn($household, 'Second', 'family', '2021-01-01');

    expect(rblBillsTicked($household))->toBe([$first->id])
        ->and($visitor->fresh()->receives_bills)->toBeFalse();
});

it('moves the tick so exactly one resident has it, and audits each change', function () {
    rblBillsEditor();
    $household = Household::factory()->create(['label' => '1b']);
    $first = rblLivesIn($household, 'First');
    $second = rblLivesIn($household, 'Alex', 'family');
    $before = AuditEntry::count();

    $this->post("/register/occupancies/{$second->id}/receives-bills")
        ->assertRedirect("/register/lots/{$household->lot_id}")
        ->assertSessionHas('status', 'Bills for household 1b now go to Alex Resident.');

    expect(rblBillsTicked($household))->toBe([$second->id])
        ->and(AuditEntry::count() - $before)->toBe(2);
});

it('refuses the tick for a visitor or someone who has moved out', function () {
    rblBillsEditor();
    $household = Household::factory()->create();
    $first = rblLivesIn($household, 'First');
    $visitor = rblLivesIn($household, 'Visiting', 'house_sitter');
    $gone = rblLivesIn($household, 'Gone', over: ['moved_out' => '2021-01-01']);

    $this->post("/register/occupancies/{$visitor->id}/receives-bills")->assertNotFound();
    $this->post("/register/occupancies/{$gone->id}/receives-bills")->assertNotFound();

    expect(rblBillsTicked($household))->toBe([$first->id]);
});

it('passes the tick on when the ticked resident moves out or is withdrawn', function () {
    rblBillsEditor();
    $household = Household::factory()->create();
    $first = rblLivesIn($household, 'First');
    $second = rblLivesIn($household, 'Second', 'family', '2021-01-01');
    $third = rblLivesIn($household, 'Third', 'tenant', '2022-01-01');

    $first->fresh()->endOn('2024-01-01', '2024-01-01');
    expect(rblBillsTicked($household))->toBe([$second->id]);

    $second->fresh()->withdraw('Entered by mistake');
    expect(rblBillsTicked($household))->toBe([$third->id]);
});

it('shows who receives the bills on the lot page, with a button for the others', function () {
    rblBillsEditor();
    $household = Household::factory()->create();
    rblLivesIn($household, 'First');
    $second = rblLivesIn($household, 'Second', 'family');

    $this->followingRedirects()->get("/register/lots/{$household->lot_id}")->assertOk()
        ->assertSee('receives household bills')
        ->assertSee("/register/occupancies/{$second->id}/receives-bills", false);
});

it('clears the tick when the only ticked resident leaves, so the next one in is the only one ticked', function () {
    rblBillsEditor();
    $household = Household::factory()->create();
    $alone = rblLivesIn($household, 'Alone');

    $alone->fresh()->endOn('2024-01-01', '2024-01-01');
    expect($alone->fresh()->receives_bills)->toBeFalse();

    $next = rblLivesIn($household, 'Next', 'tenant', '2024-02-01');
    expect(Occupancy::where('household_id', $household->id)->where('receives_bills', true)->pluck('id')->all())->toBe([$next->id]);
});

it('leaves the tick where staff put it when an old, ended entry is withdrawn', function () {
    rblBillsEditor();
    $household = Household::factory()->create();
    $old = rblLivesIn($household, 'Old', over: ['moved_out' => '2021-01-01', 'receives_bills' => true]);
    $first = rblLivesIn($household, 'First', 'tenant', '2022-01-01');
    $chosen = rblLivesIn($household, 'Chosen', 'family', '2022-02-01');
    Occupancy::moveBillsTickTo($chosen->fresh());

    $old->fresh()->withdraw('Entered twice');

    expect(rblBillsTicked($household))->toBe([$chosen->id]);
});
