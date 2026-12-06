<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Register\Models\ChangeRequest;
use Modules\Register\Models\Person;

uses(RefreshDatabase::class);

function correction(string $last = 'Asker', ?string $doneOn = null): ChangeRequest
{
    $person = Person::factory()->create(['first_name' => 'Made-up', 'last_name' => $last]);
    $request = new ChangeRequest;
    $request->person_id = $person->id;
    $request->field = 'where_i_live';
    $request->current_value = '5a';
    $request->requested_value = "Lot 7 for {$last}";
    $request->done_on = $doneOn;
    $request->save();

    return $request;
}

it('lists open corrections on the Secretary\'s page and counts them on the overview tile', function () {
    $secretary = Contact::factory()->level(AccessLevel::Secretary)->create();
    correction('Openperson');
    correction('Doneperson', '2026-11-20');

    $page = $this->actingAs($secretary)->get('/register/corrections')->assertOk();
    $page->assertSee('Lot 7 for Openperson')->assertSee('Made-up Openperson');
    expect($this->get('/register')->viewData('tiles')['corrections'])->toBe(1);
});

it('marks a correction done with a note, and it leaves the open list', function () {
    $secretary = Contact::factory()->level(AccessLevel::Secretary)->create();
    $request = correction('Mover');

    $this->actingAs($secretary)->patch("/register/corrections/{$request->id}/done", ['note' => 'Moved on the lot page'])
        ->assertRedirect('/register/corrections');

    $request->refresh();
    expect($request->done_on->toDateString())->toBe(now()->timezone('Australia/Sydney')->toDateString())
        ->and($request->done_by)->toBe($secretary->id)->and($request->done_note)->toBe('Moved on the lot page');
    expect($this->get('/register')->viewData('tiles')['corrections'])->toBe(0);
    expect(AuditEntry::where('subject_type', ChangeRequest::class)->where('action', 'update')->count())->toBe(1);

    // Doing it again changes nothing.
    $this->patch("/register/corrections/{$request->id}/done", ['note' => 'Again'])->assertRedirect('/register/corrections');
    expect($request->fresh()->done_note)->toBe('Moved on the lot page');
});

it('turns a neighbour and an auditor away from the corrections', function () {
    $request = correction();

    $this->actingAs(Contact::factory()->level(AccessLevel::Neighbour)->create());
    $this->get('/register/corrections')->assertForbidden();
    $this->patch("/register/corrections/{$request->id}/done")->assertForbidden();

    $this->actingAs(Contact::factory()->level(AccessLevel::Auditor)->create());
    $this->patch("/register/corrections/{$request->id}/done")->assertForbidden();
    expect($request->fresh()->done_on)->toBeNull();
});
