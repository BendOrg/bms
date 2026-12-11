<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Household;
use Modules\Register\Models\Occupancy;

uses(RefreshDatabase::class);

function billsEditor(): Contact
{
    $user = Contact::factory()->level(AccessLevel::Secretary)->create();
    test()->actingAs($user);

    return $user;
}

function livesIn(Household $household, string $first, string $role = 'tenant', string $from = '2020-01-01', array $over = []): Occupancy
{
    return Occupancy::factory()->create($over + [
        'household_id' => $household->id, 'role' => $role, 'moved_in' => $from,
        'contact_id' => Contact::factory()->withoutLogin()->create(['first_name' => $first, 'last_name' => 'Resident'])->id,
    ]);
}

/** @return list<int> */
function billsTicked(Household $household): array
{
    return Occupancy::current()->where('household_id', $household->id)->where('receives_bills', true)->orderBy('id')->pluck('id')->all();
}

it('ticks the first resident who makes their home in the household, never a visitor', function () {
    $household = Household::factory()->create();
    $visitor = livesIn($household, 'Visiting', 'visitor', over: ['expected_until' => '2030-01-01']);
    $first = livesIn($household, 'First');
    $second = livesIn($household, 'Second', 'family', '2021-01-01');

    expect(billsTicked($household))->toBe([$first->id])
        ->and($visitor->fresh()->receives_bills)->toBeFalse();
});

it('moves the tick so exactly one resident has it, and audits each change', function () {
    billsEditor();
    $household = Household::factory()->create(['label' => '1b']);
    $first = livesIn($household, 'First');
    $second = livesIn($household, 'Alex', 'family');
    $before = AuditEntry::count();

    $this->post("/register/occupancies/{$second->id}/receives-bills")
        ->assertRedirect("/register/lots/{$household->lot_id}")
        ->assertSessionHas('status', 'Bills for household 1b now go to Alex Resident.');

    expect(billsTicked($household))->toBe([$second->id])
        ->and(AuditEntry::count() - $before)->toBe(2);
});

it('refuses the tick for a visitor or someone who has moved out', function () {
    billsEditor();
    $household = Household::factory()->create();
    $first = livesIn($household, 'First');
    $visitor = livesIn($household, 'Visiting', 'house_sitter');
    $gone = livesIn($household, 'Gone', over: ['moved_out' => '2021-01-01']);

    $this->post("/register/occupancies/{$visitor->id}/receives-bills")->assertNotFound();
    $this->post("/register/occupancies/{$gone->id}/receives-bills")->assertNotFound();

    expect(billsTicked($household))->toBe([$first->id]);
});

it('passes the tick on when the ticked resident moves out or is withdrawn', function () {
    billsEditor();
    $household = Household::factory()->create();
    $first = livesIn($household, 'First');
    $second = livesIn($household, 'Second', 'family', '2021-01-01');
    $third = livesIn($household, 'Third', 'tenant', '2022-01-01');

    $first->fresh()->endOn('2024-01-01', '2024-01-01');
    expect(billsTicked($household))->toBe([$second->id]);

    $second->fresh()->withdraw('Entered by mistake');
    expect(billsTicked($household))->toBe([$third->id]);
});

it('shows who receives the bills on the lot page, with a button for the others', function () {
    billsEditor();
    $household = Household::factory()->create();
    livesIn($household, 'First');
    $second = livesIn($household, 'Second', 'family');

    $this->get("/register/lots/{$household->lot_id}")->assertOk()
        ->assertSee('receives household bills')
        ->assertSee("/register/occupancies/{$second->id}/receives-bills", false);
});

it('clears the tick when the only ticked resident leaves, so the next one in is the only one ticked', function () {
    billsEditor();
    $household = Household::factory()->create();
    $alone = livesIn($household, 'Alone');

    $alone->fresh()->endOn('2024-01-01', '2024-01-01');
    expect($alone->fresh()->receives_bills)->toBeFalse();

    $next = livesIn($household, 'Next', 'tenant', '2024-02-01');
    expect(Occupancy::where('household_id', $household->id)->where('receives_bills', true)->pluck('id')->all())->toBe([$next->id]);
});

it('leaves the tick where staff put it when an old, ended entry is withdrawn', function () {
    billsEditor();
    $household = Household::factory()->create();
    $old = livesIn($household, 'Old', over: ['moved_out' => '2021-01-01', 'receives_bills' => true]);
    $first = livesIn($household, 'First', 'tenant', '2022-01-01');
    $chosen = livesIn($household, 'Chosen', 'family', '2022-02-01');
    Occupancy::moveBillsTickTo($chosen->fresh());

    $old->fresh()->withdraw('Entered twice');

    expect(billsTicked($household))->toBe([$chosen->id]);
});
