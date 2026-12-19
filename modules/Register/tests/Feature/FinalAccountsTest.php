<?php

use Illuminate\Support\Str;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Register\Models\FinalAccount;
use Modules\Register\Models\Household;
use Modules\Register\Models\Occupancy;

function finalAccountFor(string $last, string $raised = '2026-11-01', ?string $doneOn = null): FinalAccount
{
    $household = Household::factory()->create(['label' => "House of {$last}"]);
    $person = Contact::factory()->create(['first_name' => 'Made-up', 'last_name' => $last]);
    $occupancy = Occupancy::factory()->create([
        'contact_id' => $person->id, 'household_id' => $household->id, 'moved_in' => '2020-01-01', 'moved_out' => '2026-10-31',
    ]);
    $account = new FinalAccount;
    $account->occupancy_id = $occupancy->id;
    $account->raised_on = $raised;
    $account->done_on = $doneOn;
    $account->save();

    return $account;
}

it('lists open accounts first, then done ones with who and when', function () {
    $user = Contact::factory()->inGroup('bookkeepers')->create();
    finalAccountFor('Doneperson', '2026-11-05', '2026-11-20');
    finalAccountFor('Openperson', '2026-11-01');

    $response = $this->actingAs($user)->get('/register/final-accounts')->assertOk();

    $response->assertSeeInOrder(['Openperson', 'Doneperson']);
    $response->assertSee('House of Openperson');
});

it('lets the bookkeeper mark an account done, with a note and an audit entry', function () {
    $user = Contact::factory()->inGroup('bookkeepers')->create();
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
    $user = Contact::factory()->inGroup('finance-team')->create();
    $account = finalAccountFor('Again', '2026-11-01', '2026-11-02');

    $this->actingAs($user)->patch("/register/final-accounts/{$account->id}/done", ['notes' => 'Later'])->assertRedirect();

    expect($account->refresh()->done_on->toDateString())->toBe('2026-11-02');
});

it('lets the auditor see the list but not mark anything done', function () {
    $user = Contact::factory()->inGroup('auditors')->create();
    $account = finalAccountFor('Seen');

    $this->actingAs($user)->get('/register/final-accounts')->assertOk();
    $this->actingAs($user)->patch("/register/final-accounts/{$account->id}/done")->assertForbidden();
    expect($account->refresh()->done_on)->toBeNull();
});

it('keeps neighbours and the secretary out', function (string $level) {
    $user = Contact::factory()->inGroup($level)->create();
    $account = finalAccountFor('Private');

    $this->actingAs($user)->get('/register/final-accounts')->assertForbidden();
    $this->actingAs($user)->patch("/register/final-accounts/{$account->id}/done")->assertForbidden();
    expect($account->refresh()->done_on)->toBeNull();
})->with(['residents', 'admin-team']);

it('counts open accounts as the overview tile does', function () {
    $user = Contact::factory()->inGroup('finance-team')->create();
    finalAccountFor('One');
    finalAccountFor('Two', '2026-11-01', '2026-11-03');

    $this->actingAs($user)->get('/register/final-accounts')->assertOk()->assertViewHas('open', fn ($open) => $open->count() === 1);
});

it('keeps the moving-out note and adds the done note under it, with the date', function () {
    $user = Contact::factory()->inGroup('bookkeepers')->create();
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
    $user = Contact::factory()->inGroup('finance-team')->create();
    $open = finalAccountFor('Gonelink');
    $done = finalAccountFor('Gonedone', '2026-11-01', '2026-11-03');
    foreach ([$open, $done] as $account) {
        $account->occupancy->contact->withdraw('Typed twice');
    }
    $kept = finalAccountFor('Keptlink');

    $response = $this->actingAs($user)->get('/register/final-accounts')->assertOk()
        ->assertSee('Gonelink')->assertSee('Gonedone')
        ->assertDontSee('/contacts/'.$open->occupancy->contact_id.'"', false)
        ->assertDontSee('/contacts/'.$done->occupancy->contact_id.'"', false)
        ->assertSee('/contacts/'.$kept->occupancy->contact_id.'"', false);
    $this->get('/contacts/'.$open->occupancy->contact_id)->assertNotFound();
});

it('asks the note for an account in a pop-up behind a Done button, and reopens it when refused', function () {
    $user = Contact::factory()->inGroup('bookkeepers')->create();
    $account = finalAccountFor('Mover');
    $id = "final-account-{$account->id}";

    $html = $this->actingAs($user)->get('/register/final-accounts')->assertOk()->getContent();
    expect($html)->toContain("data-dialog-open=\"{$id}\"")
        ->and(Str::before($html, "<dialog id=\"{$id}\""))->not->toContain('name="notes"')
        ->and(Str::between($html, "<dialog id=\"{$id}\"", '</dialog>'))->toContain('name="notes"');

    $this->followingRedirects()->from('/register/final-accounts')
        ->patch("/register/final-accounts/{$account->id}/done", ['notes' => str_repeat('x', 1001), 'dialog' => $id])
        ->assertOk()->assertSee("<dialog id=\"{$id}\" data-open-on-load", false);
});
