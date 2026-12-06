<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Register\Models\FinalAccount;
use Modules\Register\Models\Household;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\Person;

uses(RefreshDatabase::class);

function finalAccountFor(string $last, string $raised = '2026-11-01', ?string $doneOn = null): FinalAccount
{
    $household = Household::factory()->create(['label' => "House of {$last}"]);
    $person = Person::factory()->create(['first_name' => 'Made-up', 'last_name' => $last]);
    $occupancy = Occupancy::factory()->create([
        'person_id' => $person->id, 'household_id' => $household->id, 'moved_in' => '2020-01-01', 'moved_out' => '2026-10-31',
    ]);
    $account = new FinalAccount;
    $account->occupancy_id = $occupancy->id;
    $account->raised_on = $raised;
    $account->done_on = $doneOn;
    $account->save();

    return $account;
}

it('lists open accounts first, then done ones with who and when', function () {
    $user = Contact::factory()->level(AccessLevel::Bookkeeper)->create();
    finalAccountFor('Doneperson', '2026-11-05', '2026-11-20');
    finalAccountFor('Openperson', '2026-11-01');

    $response = $this->actingAs($user)->get('/register/final-accounts')->assertOk();

    $response->assertSeeInOrder(['Openperson', 'Doneperson']);
    $response->assertSee('House of Openperson');
});

it('lets the bookkeeper mark an account done, with a note and an audit entry', function () {
    $user = Contact::factory()->level(AccessLevel::Bookkeeper)->create();
    $account = finalAccountFor('Mover');

    $this->actingAs($user)->patch("/register/final-accounts/{$account->id}/done", ['notes' => 'Levies paid'])
        ->assertRedirect('/register/final-accounts');

    $account->refresh();
    expect($account->done_on->toDateString())->toBe(now()->timezone('Australia/Sydney')->toDateString())
        ->and($account->done_by)->toBe($user->id)
        ->and($account->notes)->toBe('Levies paid');
    expect(AuditEntry::query()->where('module', 'register')->where('subject_id', $account->id)->count())->toBeGreaterThan(0);

    $this->actingAs($user)->get('/register/final-accounts')->assertSee('Levies paid');
});

it('does not mark a done account done again', function () {
    $user = Contact::factory()->level(AccessLevel::Treasurer)->create();
    $account = finalAccountFor('Again', '2026-11-01', '2026-11-02');

    $this->actingAs($user)->patch("/register/final-accounts/{$account->id}/done", ['notes' => 'Later'])->assertRedirect();

    expect($account->refresh()->done_on->toDateString())->toBe('2026-11-02');
});

it('lets the auditor see the list but not mark anything done', function () {
    $user = Contact::factory()->level(AccessLevel::Auditor)->create();
    $account = finalAccountFor('Seen');

    $this->actingAs($user)->get('/register/final-accounts')->assertOk();
    $this->actingAs($user)->patch("/register/final-accounts/{$account->id}/done")->assertForbidden();
    expect($account->refresh()->done_on)->toBeNull();
});

it('keeps neighbours and the secretary out', function (AccessLevel $level) {
    $user = Contact::factory()->level($level)->create();
    $account = finalAccountFor('Private');

    $this->actingAs($user)->get('/register/final-accounts')->assertForbidden();
    $this->actingAs($user)->patch("/register/final-accounts/{$account->id}/done")->assertForbidden();
    expect($account->refresh()->done_on)->toBeNull();
})->with([AccessLevel::Neighbour, AccessLevel::Secretary]);

it('counts open accounts as the overview tile does', function () {
    $user = Contact::factory()->level(AccessLevel::Treasurer)->create();
    finalAccountFor('One');
    finalAccountFor('Two', '2026-11-01', '2026-11-03');

    $this->actingAs($user)->get('/register/final-accounts')->assertOk()->assertViewHas('open', fn ($open) => $open->count() === 1);
});

it('keeps the moving-out note and adds the done note under it, with the date', function () {
    $user = Contact::factory()->level(AccessLevel::Bookkeeper)->create();
    $account = finalAccountFor('Noted');
    $account->notes = 'Meter read 1234';
    $account->save();
    $today = now()->timezone('Australia/Sydney')->toDateString();

    $this->actingAs($user)->patch("/register/final-accounts/{$account->id}/done", ['notes' => 'Levies paid'])->assertRedirect('/register/final-accounts');

    expect($account->refresh()->notes)->toBe("Meter read 1234\n{$today}: Levies paid");

    // Done with no note leaves the moving-out note alone.
    $other = finalAccountFor('Quiet');
    $other->notes = 'Keys returned';
    $other->save();
    $this->actingAs($user)->patch("/register/final-accounts/{$other->id}/done", ['notes' => ''])->assertRedirect();
    expect($other->refresh()->notes)->toBe('Keys returned');
});

it('names a withdrawn person without a link that would not open', function () {
    $user = Contact::factory()->level(AccessLevel::Treasurer)->create();
    $open = finalAccountFor('Gonelink');
    $done = finalAccountFor('Gonedone', '2026-11-01', '2026-11-03');
    foreach ([$open, $done] as $account) {
        $account->occupancy->person->withdraw('Typed twice');
    }
    $kept = finalAccountFor('Keptlink');

    $response = $this->actingAs($user)->get('/register/final-accounts')->assertOk()
        ->assertSee('Gonelink')->assertSee('Gonedone')
        ->assertDontSee('/register/people/'.$open->occupancy->person_id.'"', false)
        ->assertDontSee('/register/people/'.$done->occupancy->person_id.'"', false)
        ->assertSee('/register/people/'.$kept->occupancy->person_id.'"', false);
    $this->get('/register/people/'.$open->occupancy->person_id)->assertNotFound();
});
